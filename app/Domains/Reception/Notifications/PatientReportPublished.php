<?php

namespace App\Domains\Reception\Notifications;

use App\Domains\Reception\Models\Acceptance;
use App\Notifications\Channels\OmantelIsmartSmsChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class PatientReportPublished extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Acceptance $acceptance)
    {
        //
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // WhatsApp is switched off: a "WhatsApp" choice is texted instead.
        return $this->acceptance->notifiesPatientBySms() ? [OmantelIsmartSmsChannel::class] : [];
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    public function toSms(mixed $notifiable): array
    {
        $portalUrl = config('services.patient_portal.url');
        $message = "Hi {$notifiable->fullName}, your medical report is ready. View it here: {$portalUrl}";

        return [$notifiable->phone, $message];
    }
}
