<?php

declare(strict_types=1);

namespace Tests\Unit\Notification;

use App\Domains\Notification\Enums\OmantelSmsResponseCode;
use App\Notifications\Channels\OmantelIsmartSmsChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class OmantelIsmartSmsChannelTest extends TestCase
{
    private function send(string $reply): void
    {
        Http::fake(['sms.test/*' => Http::response($reply)]);

        $notifiable = new class
        {
            public string $phone = '91234567';
        };
        $notification = new class extends Notification
        {
            /** @return array{0: string, 1: string} */
            public function toSms(object $notifiable): array
            {
                return [$notifiable->phone, 'Hello'];
            }
        };

        (new OmantelIsmartSmsChannel('https://sms.test/send', 'user', 'pass', 'Bion'))->send($notifiable, $notification);
    }

    public function test_reply_1_is_a_success_and_logs_no_error(): void
    {
        Log::spy();

        $this->send('1');

        Log::shouldNotHaveReceived('error');
        Http::assertSent(fn ($request) => $request['MobileNo'] === '96891234567');
    }

    public function test_an_error_code_is_logged_with_its_meaning(): void
    {
        Log::spy();

        $this->send('4');

        Log::shouldHaveReceived('error')->withArgs(
            fn (string $message) => str_contains($message, 'Credit is low.')
        )->once();
    }

    public function test_reply_codes_are_read_from_the_body(): void
    {
        $this->assertSame(OmantelSmsResponseCode::SUCCESS, OmantelSmsResponseCode::fromBody(" 1\r\n"));
        $this->assertSame(OmantelSmsResponseCode::IP_OUTSIDE_OMAN, OmantelSmsResponseCode::fromBody('21'));
        $this->assertNull(OmantelSmsResponseCode::fromBody('OK'));
        $this->assertNull(OmantelSmsResponseCode::fromBody('99'));
    }
}
