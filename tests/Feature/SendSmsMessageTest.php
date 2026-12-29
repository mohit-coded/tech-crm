<?php

namespace Tests\Feature;

use App\Jobs\SendSmsMessage;
use App\Models\Contact;
use App\Models\Location;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Fakes\FakeSmsSender;
use Tests\TestCase;

/**
 * Calls SendSmsMessage::handle() directly with a fake SmsSender — no
 * queue worker, no real Twilio API call. This is the "no authenticated
 * user" case: location_id is set explicitly on the Message/Contact
 * below rather than relying on BelongsToLocation's auto-fill.
 */
class SendSmsMessageTest extends TestCase
{
    use RefreshDatabase;

    private function makeQueuedMessage(): Message
    {
        $location = Location::factory()->create();
        $contact = Contact::factory()->create([
            'location_id' => $location->id,
            'phone' => '+15555550123',
        ]);

        return Message::factory()->create([
            'location_id' => $location->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'body' => 'Your appointment is confirmed.',
            'status' => 'queued',
        ]);
    }

    public function test_successful_send_updates_status_and_twilio_sid(): void
    {
        $message = $this->makeQueuedMessage();
        $sender = new FakeSmsSender(shouldSucceed: true, sid: 'SM1234567890');

        (new SendSmsMessage($message))->handle($sender);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('SM1234567890', $message->twilio_sid);

        $this->assertSame([['to' => '+15555550123', 'body' => 'Your appointment is confirmed.']], $sender->calls);
    }

    public function test_failed_send_marks_the_message_failed_and_logs_the_error_instead_of_throwing(): void
    {
        Log::spy();

        $message = $this->makeQueuedMessage();
        $sender = new FakeSmsSender(shouldSucceed: false, errorMessage: 'The number is not a valid phone number.');

        (new SendSmsMessage($message))->handle($sender);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertNull($message->twilio_sid);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $logMessage, array $context) => $logMessage === 'SMS send failed'
                && $context['message_id'] === $message->id
                && $context['error'] === 'The number is not a valid phone number.'
        );
    }

    /**
     * Normally impossible (messages.contact_id cascades on delete), but the
     * job must not fatal if it ever happens. Same outcome as any other
     * send failure: logged, marked failed, no exception escaping the job,
     * and the sender never called.
     *
     * Simulated by pointing the in-memory model at a missing contact id
     * (synced as original, so update() won't try to write it): deleting
     * the contact would cascade-delete the message too, and SQLite ignores
     * PRAGMA foreign_keys=OFF inside RefreshDatabase's transaction.
     */
    public function test_a_message_whose_contact_no_longer_exists_is_marked_failed_without_throwing(): void
    {
        Log::spy();

        $message = $this->makeQueuedMessage();
        $message->contact_id = 999999;
        $message->syncOriginalAttribute('contact_id');

        $sender = new FakeSmsSender();

        (new SendSmsMessage($message))->handle($sender);

        $this->assertSame([], $sender->calls);
        $this->assertSame('failed', $message->fresh()->status);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $logMessage, array $context) => $logMessage === 'SMS send failed'
                && $context['message_id'] === $message->id
        );
    }
}
