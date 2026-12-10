<?php

declare(strict_types=1);

namespace Tests\Unit\Notification;

use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Notifications\WelcomeNotification;
use App\Domains\Referrer\Models\Referrer;
use App\Notifications\Channels\OmantelIsmartSmsChannel;
use Tests\TestCase;

class WelcomeNotificationTest extends TestCase
{
    /** @param array<string, mixed> $howReport */
    private function notification(array $howReport): WelcomeNotification
    {
        $acceptance = new Acceptance;
        $acceptance->howReport = $howReport;

        return new WelcomeNotification($acceptance, null);
    }

    public function test_patient_is_texted_when_sms_was_chosen(): void
    {
        $this->assertContains(OmantelIsmartSmsChannel::class, $this->notification(['sms' => true])->via(new Patient));
    }

    public function test_patient_is_texted_when_whatsapp_was_chosen_because_whatsapp_is_off(): void
    {
        $via = $this->notification(['whatsapp' => true])->via(new Patient);

        $this->assertSame(['database', OmantelIsmartSmsChannel::class], $via);
    }

    public function test_patient_is_not_texted_without_sms_or_whatsapp(): void
    {
        $this->assertNotContains(OmantelIsmartSmsChannel::class, $this->notification(['print' => true])->via(new Patient));
    }

    public function test_referrer_is_never_texted(): void
    {
        $via = $this->notification(['sms' => true, 'sendToReferrer' => true])->via(new Referrer);

        $this->assertNotContains(OmantelIsmartSmsChannel::class, $via);
    }
}
