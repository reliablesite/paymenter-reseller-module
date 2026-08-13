<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to admin recipients after a catalog sync run completes, summarizing
 * how many products were updated, skipped, or failed. Gated by the
 * `sync_report_enabled` extension config — off by default.
 */
class SyncReportNotification extends Notification
{
    use Queueable;

    /**
     * @param array{
     *     total: int,
     *     updated: int,
     *     skipped_frozen: int,
     *     not_found: int,
     *     failed: int,
     *     options_changed: int,
     *     options_removed: int,
     *     options_retained: int,
     *     duration_seconds: float,
     *     ran_at: \DateTimeInterface,
     *     trigger: string
     * } $stats
     */
    public function __construct(public readonly array $stats) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $s = $this->stats;
        $subject = sprintf(
            '[ReliableSite] Catalog sync report — %d updated, %d failed',
            $s['updated'] ?? 0,
            $s['failed'] ?? 0
        );

        $msg = (new MailMessage)
            ->subject($subject)
            ->greeting('ReliableSite catalog sync finished.')
            ->line('Run details:')
            ->line('• Started: ' . ($s['ran_at']?->format('Y-m-d H:i:s T') ?? 'unknown'))
            ->line('• Duration: ' . number_format((float) ($s['duration_seconds'] ?? 0), 2) . ' seconds')
            ->line('• Triggered by: ' . ($s['trigger'] ?? 'scheduler'))
            ->line(' ')
            ->line('Results:')
            ->line('• Tracked products processed: ' . ($s['total'] ?? 0))
            ->line('• Updated (price / name / description / stock changed): ' . ($s['updated'] ?? 0))
            ->line('• Skipped (frozen): ' . ($s['skipped_frozen'] ?? 0))
            ->line('• Not found in upstream catalog: ' . ($s['not_found'] ?? 0))
            ->line('• Failed: ' . ($s['failed'] ?? 0));

        $msg->line(' ')
            ->line('Configurable options:')
            ->line('• Groups / options created or repriced: ' . ($s['options_changed'] ?? 0))
            ->line('• Withdrawn options removed: ' . ($s['options_removed'] ?? 0))
            ->line('• Kept despite withdrawal (still selected by a service): ' . ($s['options_retained'] ?? 0));

        if (($s['options_retained'] ?? 0) > 0) {
            $msg->line('Those retained options are dropped automatically once the last service using them is gone.');
        }

        if (($s['failed'] ?? 0) > 0) {
            $msg->line(' ')->line('See laravel.log for per-product failure details.');
        }

        return $msg;
    }
}
