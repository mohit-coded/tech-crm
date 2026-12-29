<?php

namespace App\Http\Controllers;

use App\Models\CampaignEnrollment;
use App\Models\Contact;
use App\Models\Location;
use App\Models\Message;
use App\Services\EnrollsContacts;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TwilioWebhookController extends Controller
{
    /** Standard carrier opt-out keywords (matched whole-message only). */
    private const OPT_OUT_KEYWORDS = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'];

    /**
     * Re-subscribe keywords; clear a previous opt-out. Deliberately
     * stricter than Twilio's own list: no YES, because a stray "yes"
     * (to anything) must never re-subscribe someone who texted STOP.
     */
    private const OPT_IN_KEYWORDS = ['START', 'UNSTOP'];

    public function sms(Request $request): Response
    {
        $to = (string) $request->input('To');

        // Matching by the 'To' number against locations.twilio_phone_number
        // is inherently cross-tenant — there's no location_id to scope this
        // by yet, we're discovering it. That's safe specifically because
        // VerifyTwilioSignature has already run and proven this request
        // came from OUR Twilio account about a message sent to one of OUR
        // verified numbers — we're trusting Twilio's signed assertion of
        // which of our own numbers received it, not an arbitrary claim
        // from an unauthenticated client the way a public form submission
        // would be.
        $location = Location::where('twilio_phone_number', $to)->first();

        if (! $location) {
            // Not a transient failure — retrying won't make an unrecognized
            // number recognized. Respond 200 so Twilio doesn't retry.
            return $this->emptyTwiml();
        }

        $from = (string) $request->input('From');

        // Scoped explicitly by location_id, same discipline as Funnels'
        // public routes — BelongsToLocation's scope is inert here (no
        // authenticated user), so this filter is what actually keeps the
        // lookup tenant-safe.
        $contact = Contact::where('location_id', $location->id)
            ->where('phone', $from)
            ->first();

        if (! $contact) {
            $contact = Contact::create([
                'location_id' => $location->id,
                'first_name' => $from,
                'phone' => $from,
            ]);
        }

        $body = (string) $request->input('Body');

        Message::create([
            'location_id' => $location->id,
            'contact_id' => $contact->id,
            'direction' => 'inbound',
            'body' => $body,
            'twilio_sid' => $request->input('MessageSid'),
            'status' => 'received',
        ]);

        $this->applyOptOutKeyword($contact, $body);

        return $this->emptyTwiml();
    }

    /**
     * STOP/START handling. Only a message that is exactly a keyword
     * (ignoring case and surrounding whitespace) counts, so "please don't
     * stop texting me" changes nothing. $contact was resolved above
     * scoped to this location, so another tenant's contact with the same
     * phone number is never touched.
     *
     * Twilio's own Advanced Opt-Out also blocks sends to a number that
     * texted STOP to our number, at their end; this is our record of it,
     * so we stop trying (and show staff why) instead of hitting Twilio
     * errors.
     */
    private function applyOptOutKeyword(Contact $contact, string $body): void
    {
        $keyword = strtoupper(trim($body));

        if (in_array($keyword, self::OPT_OUT_KEYWORDS, true)) {
            $contact->update(['sms_opted_out_at' => now()]);

            // Explicit location_id, same discipline as the contact lookup:
            // no authenticated user here, so BelongsToLocation is inert.
            $enrollments = CampaignEnrollment::where('location_id', $contact->location_id)
                ->where('contact_id', $contact->id)
                ->where('status', 'active')
                ->get();

            $enroller = app(EnrollsContacts::class);
            foreach ($enrollments as $enrollment) {
                $enroller->cancel($enrollment);
            }

            return;
        }

        if (in_array($keyword, self::OPT_IN_KEYWORDS, true)) {
            $contact->update(['sms_opted_out_at' => null]);
        }
    }

    /**
     * A minimal valid empty TwiML response — tells Twilio the webhook
     * succeeded and there's no reply to send.
     */
    private function emptyTwiml(): Response
    {
        return response(
            '<?xml version="1.0" encoding="UTF-8"?><Response></Response>',
            200,
            ['Content-Type' => 'text/xml']
        );
    }
}
