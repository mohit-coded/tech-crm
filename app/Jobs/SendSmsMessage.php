<?php

namespace App\Jobs;

use App\Models\Message;
use App\Services\SmsSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a Message already created with status 'queued'. Runs with no
 * authenticated user (queued jobs never have one), so location_id must
 * already be set on $message before this job ever runs — nothing here
 * can rely on Auth::user() or BelongsToLocation's creating() auto-fill.
 */
class SendSmsMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Message $message)
    {
    }

    public function handle(SmsSender $sender): void
    {
        // Fresh read, not the relation possibly cached on $this->message:
        // the contact may have texted STOP between queueing and now.
        $contact = $this->message->contact()->first();

        // Shouldn't happen (contact_id cascades on delete), but if it does,
        // fail like any other send failure rather than fatal the job.
        // Before the opt-out check existed, this case surfaced inside the
        // try/catch below as an ErrorException from reading ->phone on
        // null, with the same result: logged error + status 'failed'.
        if (! $contact) {
            $this->logFailure('Contact not found');

            return;
        }

        if ($contact->hasOptedOutOfSms()) {
            // Expected outcome, not an error: logged at info, not error.
            Log::info('SMS not sent: contact opted out', ['message_id' => $this->message->id]);

            $this->message->update([
                'status' => 'failed',
                'failure_reason' => Message::FAILURE_OPTED_OUT,
            ]);

            return;
        }

        try {
            $result = $sender->send($contact->phone, $this->message->body);
        } catch (Throwable $e) {
            // Defensive: SmsSender implementations are expected to catch
            // their own failures and return a failed SmsSendResult (see
            // TwilioSmsSender), but if something unexpected still throws,
            // it must be logged here, not left to bubble up and fail the
            // job noisily.
            $this->logFailure($e->getMessage());

            return;
        }

        if ($result->successful) {
            $this->message->update([
                'status' => 'sent',
                'twilio_sid' => $result->sid,
            ]);

            return;
        }

        $this->logFailure($result->errorMessage);
    }

    private function logFailure(?string $errorMessage): void
    {
        Log::error('SMS send failed', [
            'message_id' => $this->message->id,
            'error' => $errorMessage,
        ]);

        $this->message->update(['status' => 'failed']);
    }
}
