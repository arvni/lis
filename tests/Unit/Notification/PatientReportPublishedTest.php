<?php

namespace Tests\Unit\Notification;

use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Notifications\PatientReportPublished;
use App\Notifications\Channels\OmantelIsmartSmsChannel;
use App\Notifications\Channels\TwilioWhatsAppTemplateChannel;
use Mockery;
use Tests\TestCase;

class PatientReportPublishedTest extends TestCase
{
    private function makeAcceptance(array $howReport = []): Acceptance
    {
        $acceptance = Mockery::mock(Acceptance::class)->makePartial();
        $acceptance->shouldReceive('load')->andReturnSelf();
        $acceptance->shouldReceive('getAttribute')->with('howReport')->andReturn($howReport);
        $acceptance->shouldReceive('getAttribute')->with('acceptanceItems')->andReturn(collect([]));
        $acceptance->shouldReceive('getAttribute')->with('id')->andReturn(1);
        $acceptance->howReport = $howReport;
        $acceptance->acceptanceItems = collect([]);
        $acceptance->id = 1;

        return $acceptance;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // N-12: via() includes the SMS channel when howReport.sms = true
    // (patient reports are delivered over SMS/WhatsApp, not email).
    // -------------------------------------------------------------------------

    public function test_patient_report_published_via_returns_sms_channel_when_flag_set(): void
    {
        $acceptance = $this->makeAcceptance(['sms' => true, 'whatsapp' => false]);
        $notification = new PatientReportPublished($acceptance);

        $via = $notification->via(new \stdClass);

        $this->assertContains(OmantelIsmartSmsChannel::class, $via);
        $this->assertNotContains(TwilioWhatsAppTemplateChannel::class, $via);
    }

    // -------------------------------------------------------------------------
    // N-13: WhatsApp is switched off — a WhatsApp choice is texted over SMS instead
    // -------------------------------------------------------------------------

    public function test_patient_report_published_texts_a_whatsapp_choice(): void
    {
        $acceptance = $this->makeAcceptance(['email' => false, 'whatsapp' => true]);
        $notification = new PatientReportPublished($acceptance);

        $via = $notification->via(new \stdClass);

        $this->assertSame([OmantelIsmartSmsChannel::class], $via);
    }

    // -------------------------------------------------------------------------
    // N-14: via() returns empty array when neither flag is set
    // -------------------------------------------------------------------------

    public function test_patient_report_published_via_returns_empty_when_no_flags(): void
    {
        $acceptance = $this->makeAcceptance([]);
        $notification = new PatientReportPublished($acceptance);

        $via = $notification->via(new \stdClass);

        $this->assertEmpty($via);
    }

    // -------------------------------------------------------------------------
    // N-15: toSms() returns [phone, message] with the patient portal link.
    // -------------------------------------------------------------------------

    public function test_patient_report_published_to_sms_returns_phone_and_portal_message(): void
    {
        config(['services.patient_portal.url' => 'https://portal.example.com']);

        $acceptance = $this->makeAcceptance(['sms' => true]);
        $notification = new PatientReportPublished($acceptance);

        $notifiable = new \stdClass;
        $notifiable->fullName = 'Test Patient';
        $notifiable->phone = '+96891234567';

        [$to, $message] = $notification->toSms($notifiable);

        $this->assertEquals('+96891234567', $to);
        $this->assertStringContainsString('Test Patient', $message);
        $this->assertStringContainsString('https://portal.example.com', $message);
    }
}
