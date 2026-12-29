<?php

namespace Tests\Feature;

use App\Jobs\SendCampaignStep;
use App\Jobs\SendSmsMessage;
use App\Models\Campaign;
use App\Models\CampaignEnrollment;
use App\Models\CampaignStep;
use App\Models\Contact;
use App\Models\Location;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeSmsSender;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

/**
 * SMS opt-out: inbound STOP/START keywords via the Twilio webhook, and
 * the guards that keep every outbound path (manual send, SendSmsMessage,
 * SendCampaignStep) from texting an opted-out contact.
 */
class SmsOptOutTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_TOKEN = 'test-auth-token';

    private const OUR_NUMBER = '+15551234567';

    private const THEIR_NUMBER = '+15559876543';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.twilio.token' => self::AUTH_TOKEN]);
    }

    /**
     * Posts a correctly signed inbound SMS, the same way TwilioWebhookTest does.
     */
    private function receiveSms(string $body, string $to = self::OUR_NUMBER, string $from = self::THEIR_NUMBER)
    {
        $params = [
            'To' => $to,
            'From' => $from,
            'Body' => $body,
            'MessageSid' => 'SM'.str_pad((string) random_int(1, PHP_INT_MAX), 32, '0', STR_PAD_LEFT),
        ];

        $signature = (new RequestValidator(self::AUTH_TOKEN))->computeSignature(url('/webhooks/twilio/sms'), $params);

        return $this->withHeaders(['X-Twilio-Signature' => $signature])
            ->post('/webhooks/twilio/sms', $params);
    }

    /**
     * @return array{0: Location, 1: Contact}
     */
    private function makeLocationWithContact(array $contactAttributes = []): array
    {
        $location = Location::factory()->create(['twilio_phone_number' => self::OUR_NUMBER]);
        $contact = Contact::factory()->create(array_merge([
            'location_id' => $location->id,
            'phone' => self::THEIR_NUMBER,
        ], $contactAttributes));

        return [$location, $contact];
    }

    private function makeEnrollment(Contact $contact, string $status = 'active', array $steps = []): CampaignEnrollment
    {
        $campaign = Campaign::factory()->create(['location_id' => $contact->location_id]);

        foreach ($steps as $i => $definition) {
            CampaignStep::factory()->create(array_merge([
                'campaign_id' => $campaign->id,
                'position' => $i,
            ], $definition));
        }

        return CampaignEnrollment::create([
            'location_id' => $contact->location_id,
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'status' => $status,
        ]);
    }

    // --- Inbound keywords ---

    public static function optOutKeywords(): array
    {
        return [
            'STOP' => ['STOP'],
            'STOPALL' => ['STOPALL'],
            'UNSUBSCRIBE' => ['UNSUBSCRIBE'],
            'CANCEL' => ['CANCEL'],
            'END' => ['END'],
            'QUIT' => ['QUIT'],
            'lowercase with surrounding whitespace' => ["  stop \n"],
            'mixed case' => ['Unsubscribe'],
        ];
    }

    #[DataProvider('optOutKeywords')]
    public function test_an_opt_out_keyword_opts_the_contact_out_and_still_stores_the_message(string $body): void
    {
        $this->freezeSecond(); // the column stores whole seconds
        [$location, $contact] = $this->makeLocationWithContact();

        $this->receiveSms($body)->assertOk();

        $this->assertTrue($contact->fresh()->sms_opted_out_at->equalTo(now()));

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame($contact->id, $message->contact_id);
        $this->assertSame($location->id, $message->location_id);
        $this->assertSame('inbound', $message->direction);
        $this->assertSame($body, $message->body);
    }

    public function test_stop_from_an_unknown_number_creates_the_contact_already_opted_out(): void
    {
        Location::factory()->create(['twilio_phone_number' => self::OUR_NUMBER]);

        $this->receiveSms('STOP')->assertOk();

        $this->assertNotNull(Contact::withoutGlobalScopes()->sole()->sms_opted_out_at);
    }

    public static function optInKeywords(): array
    {
        return [
            'START' => ['START'],
            'UNSTOP' => ['UNSTOP'],
            'lowercase with whitespace' => [' start '],
        ];
    }

    #[DataProvider('optInKeywords')]
    public function test_an_opt_in_keyword_clears_a_previous_opt_out(string $body): void
    {
        [, $contact] = $this->makeLocationWithContact(['sms_opted_out_at' => now()->subDay()]);

        $this->receiveSms($body)->assertOk();

        $this->assertNull($contact->fresh()->sms_opted_out_at);
        $this->assertSame(1, Message::withoutGlobalScopes()->count());
    }

    public static function nonOptInReplies(): array
    {
        return [
            'YES' => ['YES'],
            'lowercase yes' => [' yes '],
        ];
    }

    /**
     * Stricter than Twilio on purpose: a stray "yes" must never
     * re-subscribe someone who texted STOP. Only START/UNSTOP do.
     */
    #[DataProvider('nonOptInReplies')]
    public function test_yes_does_not_opt_an_opted_out_contact_back_in(string $body): void
    {
        [, $contact] = $this->makeLocationWithContact(['sms_opted_out_at' => now()->subDay()]);

        $this->receiveSms($body)->assertOk();

        $this->assertNotNull($contact->fresh()->sms_opted_out_at);
        $this->assertSame($body, Message::withoutGlobalScopes()->sole()->body);
    }

    public function test_stop_cancels_only_the_contacts_active_enrollments(): void
    {
        [$location, $contact] = $this->makeLocationWithContact();

        $active = $this->makeEnrollment($contact);
        $alsoActive = $this->makeEnrollment($contact);
        $completed = $this->makeEnrollment($contact, 'completed');

        $otherContact = Contact::factory()->create(['location_id' => $location->id, 'phone' => '+15550000000']);
        $otherContactsEnrollment = $this->makeEnrollment($otherContact);

        $this->receiveSms('STOP')->assertOk();

        $this->assertSame('cancelled', $active->fresh()->status);
        $this->assertSame('cancelled', $alsoActive->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame('active', $otherContactsEnrollment->fresh()->status);
    }

    public function test_stop_never_touches_another_tenants_contact_with_the_same_phone_number(): void
    {
        [, $contact] = $this->makeLocationWithContact();

        $otherLocation = Location::factory()->create(['twilio_phone_number' => '+15557770000']);
        $otherTenantsContact = Contact::factory()->create([
            'location_id' => $otherLocation->id,
            'phone' => self::THEIR_NUMBER,
        ]);
        $otherTenantsEnrollment = $this->makeEnrollment($otherTenantsContact);

        $this->receiveSms('STOP')->assertOk();

        $this->assertNotNull($contact->fresh()->sms_opted_out_at);
        $this->assertNull($otherTenantsContact->fresh()->sms_opted_out_at);
        $this->assertSame('active', $otherTenantsEnrollment->fresh()->status);
    }

    public static function sentencesContainingStop(): array
    {
        return [
            'stop mid-sentence' => ["Please don't stop texting me"],
            'stop plus more words' => ['STOP please'],
            'stop with punctuation' => ['Stop!'],
            'start mid-sentence' => ['When do we start?'],
        ];
    }

    #[DataProvider('sentencesContainingStop')]
    public function test_a_message_that_merely_contains_a_keyword_does_not_change_opt_out_state(string $body): void
    {
        [, $optedIn] = $this->makeLocationWithContact();
        $enrollment = $this->makeEnrollment($optedIn);

        $this->receiveSms($body)->assertOk();

        $this->assertNull($optedIn->fresh()->sms_opted_out_at);
        $this->assertSame('active', $enrollment->fresh()->status);
        $this->assertSame($body, Message::withoutGlobalScopes()->sole()->body);
    }

    public function test_a_sentence_containing_start_does_not_opt_an_opted_out_contact_back_in(): void
    {
        [, $contact] = $this->makeLocationWithContact(['sms_opted_out_at' => now()->subDay()]);

        $this->receiveSms('Can we start over?')->assertOk();

        $this->assertNotNull($contact->fresh()->sms_opted_out_at);
    }

    // --- Outbound guards ---

    public function test_send_sms_message_does_not_call_the_sender_for_an_opted_out_contact(): void
    {
        [$location, $contact] = $this->makeLocationWithContact(['sms_opted_out_at' => now()]);

        $message = Message::factory()->create([
            'location_id' => $location->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'body' => 'Hello',
            'status' => 'queued',
        ]);
        $sender = new FakeSmsSender();

        (new SendSmsMessage($message))->handle($sender);

        $this->assertSame([], $sender->calls);
        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('contact opted out', $message->failure_reason);
    }

    public function test_send_sms_message_rechecks_opt_out_at_send_time(): void
    {
        // Queued while opted in, contact texts STOP before the worker runs.
        [$location, $contact] = $this->makeLocationWithContact();
        $message = Message::factory()->create([
            'location_id' => $location->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'body' => 'Hello',
            'status' => 'queued',
        ]);
        $job = new SendSmsMessage($message);

        $contact->update(['sms_opted_out_at' => now()]);

        $sender = new FakeSmsSender();
        $job->handle($sender);

        $this->assertSame([], $sender->calls);
        $this->assertSame('failed', $message->fresh()->status);
    }

    public function test_a_campaign_step_for_an_opted_out_contact_sends_nothing_and_stops_the_chain(): void
    {
        Queue::fake();

        [$location, $contact] = $this->makeLocationWithContact(['sms_opted_out_at' => now()]);
        $enrollment = $this->makeEnrollment($contact, 'active', [
            ['channel' => 'sms', 'body' => 'Step one', 'delay_minutes' => 0],
            ['channel' => 'sms', 'body' => 'Step two', 'delay_minutes' => 30],
        ]);
        $firstStep = CampaignStep::where('campaign_id', $enrollment->campaign_id)->where('position', 0)->sole();

        (new SendCampaignStep($enrollment, $firstStep))->handle();

        Queue::assertNotPushed(SendSmsMessage::class);
        Queue::assertNotPushed(SendCampaignStep::class);

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame($location->id, $message->location_id);
        $this->assertSame('failed', $message->status);
        $this->assertSame('contact opted out', $message->failure_reason);

        $this->assertSame('cancelled', $enrollment->fresh()->status);
    }

    public function test_manual_send_to_an_opted_out_contact_is_blocked_with_a_visible_error(): void
    {
        Queue::fake();

        [$location, $contact] = $this->makeLocationWithContact(['sms_opted_out_at' => now()]);
        $user = User::factory()->create(['current_location_id' => $location->id]);
        $user->locations()->attach($location->id, ['role' => 'owner']);
        $this->actingAs($user);

        $this->from(route('conversations.show', $contact))
            ->post('/messages', ['contact_id' => $contact->id, 'body' => 'Are you there?'])
            ->assertRedirect(route('conversations.show', $contact))
            ->assertSessionHasErrors('body');

        $this->assertSame(0, Message::withoutGlobalScopes()->count());
        Queue::assertNotPushed(SendSmsMessage::class);

        $this->get(route('conversations.show', $contact))
            ->assertOk()
            ->assertSee('This contact has opted out of SMS');
    }

    // --- Badges ---

    public function test_opted_out_badge_shows_on_the_conversation_and_contact_pages(): void
    {
        [$location, $optedOut] = $this->makeLocationWithContact(['sms_opted_out_at' => now()]);
        $user = User::factory()->create(['current_location_id' => $location->id]);
        $user->locations()->attach($location->id, ['role' => 'owner']);
        $this->actingAs($user);

        $this->get(route('conversations.show', $optedOut))->assertOk()->assertSee('Opted out of SMS');
        $this->get(route('contacts.edit', $optedOut))->assertOk()->assertSee('Opted out of SMS');
        $this->get(route('contacts.index'))->assertOk()->assertSee('Opted out of SMS');
    }

    public function test_no_badge_for_a_contact_who_has_not_opted_out(): void
    {
        [$location, $contact] = $this->makeLocationWithContact();
        $user = User::factory()->create(['current_location_id' => $location->id]);
        $user->locations()->attach($location->id, ['role' => 'owner']);
        $this->actingAs($user);

        $this->get(route('conversations.show', $contact))->assertOk()->assertDontSee('Opted out of SMS');
        $this->get(route('contacts.edit', $contact))->assertOk()->assertDontSee('Opted out of SMS');
        $this->get(route('contacts.index'))->assertOk()->assertDontSee('Opted out of SMS');
    }
}
