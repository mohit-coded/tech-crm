<?php

namespace App\Services;

use App\Jobs\SendCampaignStep;
use App\Models\Campaign;
use App\Models\CampaignEnrollment;
use App\Models\Contact;

/**
 * Enrolls a contact in a campaign and cancels an enrollment. enroll() is
 * called by the trigger listeners (EnrollContactsOnStageEntry,
 * EnrollContactsOnAppointmentCompletion); cancel() by the Twilio STOP
 * handler and SendCampaignStep's opt-out guard. Those can run with no
 * authenticated user (public routes, webhooks, queued jobs), so
 * location_id is always set explicitly here, never via
 * BelongsToLocation's creating() auto-fill.
 */
class EnrollsContacts
{
    public function enroll(Contact $contact, Campaign $campaign): CampaignEnrollment
    {
        $enrollment = CampaignEnrollment::create([
            'location_id' => $campaign->location_id,
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'status' => 'active',
        ]);

        $firstStep = $campaign->steps()->first();

        if ($firstStep) {
            SendCampaignStep::dispatch($enrollment, $firstStep)
                ->delay(now()->addMinutes($firstStep->delay_minutes));
        }

        return $enrollment;
    }

    public function cancel(CampaignEnrollment $enrollment): void
    {
        $enrollment->update(['status' => 'cancelled']);
    }
}
