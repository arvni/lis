<?php

namespace App\Domains\Reception\Notifications;

use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\Patient;
use App\Notifications\Channels\OmantelIsmartSmsChannel;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WelcomeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public Acceptance $acceptance;

    public ?string $reportDate;

    public function __construct(Acceptance $acceptance, ?string $reportDate)
    {
        $this->acceptance = $acceptance;
        $this->reportDate = $reportDate;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $via = ['database'];

        // Only patients are texted (referrers have no "phone"), and only when SMS — or the
        // switched-off WhatsApp, which is texted instead — was chosen.
        if ($notifiable instanceof Patient && $this->acceptance->notifiesPatientBySms()) {
            $via[] = OmantelIsmartSmsChannel::class;
        }
        if (! empty($this->acceptance->howReport['email'])) {
            $via[] = 'mail';
        }

        return $via;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Your Request is Being Processed')
            ->greeting('Hello '.$notifiable->fullName.'!')
            ->line('Great news! We have started processing your request.')
            ->line('Our team is working on it, and you will be notified once it\'s completed.')
            ->line('If you have any questions in the meantime, please don\'t hesitate to contact us.')
            ->action('Check Status', url('/dashboard'))
            ->line('Thank you for your patience!');

        return $message;
    }

    /**
     * Address the mail channel should be delivered to, overriding the
     * notifiable's default. Read by the notifiable's routeNotificationForMail().
     */
    public function routeAddressForMail(): ?string
    {
        return $this->acceptance->howReport['emailAddress'] ?? null;
    }

    /**
     * Get the SMS representation of the notification.
     *
     * @param  mixed  $notifiable
     */
    public function toSms($notifiable): array
    {
        $reportLine = $this->reportDate
            ? ' Your report will be ready by '.Carbon::parse($this->reportDate)->format('d/m/Y').'.'
            : '';

        return [$notifiable->phone, "Welcome, {$notifiable->fullName}!{$reportLine} Thank you for trusting Bion Genetic Laboratory!"];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Processing Started',
            'message' => 'Your request is now being processed.',
            'model_id' => $this->acceptance->id,
        ];
    }
}
