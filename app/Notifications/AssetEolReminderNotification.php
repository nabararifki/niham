<?php

namespace App\Notifications;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AssetEolReminderNotification extends Notification
{
    use Queueable;

    /**
     * @param  array<int, array{
     *     uuid: string,
     *     tag: string,
     *     name: string,
     *     eol_date: string,
     *     days_remaining: int,
     *     location: ?string,
     *     department_name: ?string,
     *     property_name: ?string,
     * }>  $assets
     */
    public function __construct(
        public array $assets,
        public int $reminderDays,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $hasScope = (bool) $notifiable->notify_department || (bool) $notifiable->notify_all_properties;

        if ($notifiable->notify_email && $notifiable->email_frequency === 'immediate' && $hasScope) {
            return ['database', 'mail'];
        }

        return ['database'];
    }

    /**
     * Build the target URL (UUID-based for single asset, filtered index for summary).
     */
    protected function buildUrl(): string
    {
        if (count($this->assets) === 1) {
            return route('assets.show', $this->assets[0]['uuid']);
        }

        return route('assets.index', [
            'eol_status' => 'upcoming',
            'eol_days' => $this->reminderDays,
        ]);
    }

    /**
     * Build the localized notification message (compatible with bell dropdown & email digest).
     */
    protected function buildMessage(): string
    {
        $count = count($this->assets);

        if ($count === 1) {
            $item = $this->assets[0];
            $formattedDate = Carbon::parse($item['eol_date'])->format('d M Y');
            $daysRemaining = (int) $item['days_remaining'];

            if ($daysRemaining <= 0) {
                return __('messages.eol_notif_single_today', [
                    'name' => $item['name'],
                    'tag' => $item['tag'],
                    'date' => $formattedDate,
                ]);
            }

            return __('messages.eol_notif_single_days', [
                'name' => $item['name'],
                'tag' => $item['tag'],
                'days' => $daysRemaining,
                'date' => $formattedDate,
            ]);
        }

        $sample = collect($this->assets)
            ->take(3)
            ->map(fn (array $item): string => "{$item['name']} ({$item['tag']})")
            ->implode(', ');

        if ($count > 3) {
            $sample .= ' '.__('messages.eol_notif_and_more', ['count' => $count - 3]);
        }

        return __('messages.eol_notif_summary', [
            'count' => $count,
            'days' => $this->reminderDays,
            'sample' => $sample,
        ]);
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->assets);
        $url = $this->buildUrl();

        if ($count === 1) {
            $item = $this->assets[0];
            $formattedDate = Carbon::parse($item['eol_date'])->format('d M Y');
            $daysRemaining = (int) $item['days_remaining'];
            $daysText = $daysRemaining <= 0
                ? __('messages.eol_mail_days_today')
                : __('messages.eol_mail_days_left', ['days' => $daysRemaining]);

            $mail = (new MailMessage)
                ->subject(__('messages.eol_mail_single_subject', [
                    'name' => $item['name'],
                    'tag' => $item['tag'],
                ]))
                ->line($this->buildMessage())
                ->line('**'.__('messages.tag').':** '.$item['tag'])
                ->line('**'.__('messages.name').':** '.$item['name'])
                ->line('**'.__('messages.eol_date').':** '.$formattedDate.' ('.$daysText.')');

            if (! empty($item['location'])) {
                $mail->line('**'.__('messages.locations').':** '.$item['location']);
            }
            if (! empty($item['department_name'])) {
                $mail->line('**'.__('messages.department').':** '.$item['department_name']);
            }

            return $mail
                ->action(__('messages.view_asset'), $url)
                ->line(__('messages.eol_mail_footer'));
        }

        $mail = (new MailMessage)
            ->subject(__('messages.eol_mail_summary_subject', [
                'count' => $count,
                'days' => $this->reminderDays,
            ]))
            ->line(__('messages.eol_mail_summary_intro', [
                'count' => $count,
                'days' => $this->reminderDays,
            ]));

        foreach (array_slice($this->assets, 0, 20) as $item) {
            $formattedDate = Carbon::parse($item['eol_date'])->format('d M Y');
            $daysRemaining = (int) $item['days_remaining'];
            $daysText = $daysRemaining <= 0
                ? __('messages.eol_mail_days_today')
                : __('messages.eol_mail_days_left', ['days' => $daysRemaining]);

            $mail->line("- **{$item['tag']}** — {$item['name']} (EOL: {$formattedDate}, {$daysText})");
        }

        if ($count > 20) {
            $mail->line(__('messages.eol_mail_more_assets', ['count' => $count - 20]));
        }

        return $mail
            ->action(__('messages.view_upcoming_eol_assets'), $url)
            ->line(__('messages.eol_mail_footer'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'eol_reminder',
            'count' => count($this->assets),
            'reminder_days' => $this->reminderDays,
            'asset_uuids' => array_values(array_column($this->assets, 'uuid')),
            'message' => $this->buildMessage(),
            'url' => $this->buildUrl(),
        ];
    }
}
