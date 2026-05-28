<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Notifications;

use App\Models\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Paymenter\Extensions\Servers\ReliableSite\Admin\Pages\ReliableSitePendingOrdersPage;

class PendingAssignmentNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly Service $service) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $service = $this->service;
        $user = $service->user;
        $product = $service->product;

        return (new MailMessage)
            ->subject('[ReliableSite] New order awaiting server assignment — ' . ($user->name ?? $user->email ?? 'unknown'))
            ->greeting('A ReliableSite order is ready to fulfill.')
            ->line('Customer: ' . ($user->name ?? '(no name)') . ' <' . ($user->email ?? '') . '>')
            ->line('Product: ' . ($product->name ?? 'Unknown'))
            ->line('Service ID: #' . $service->id)
            ->line('Received: ' . $service->created_at?->toDayDateTimeString())
            ->action('Open Pending Orders', $this->pendingOrdersUrl())
            ->line('Open the ReliableSite Pending Orders page in admin to assign a server to this service.');
    }

    /**
     * Resolve the URL of the Pending Orders Filament page via Filament's own
     * URL generator so the route stays correct regardless of how Filament
     * derives the slug from the class name.
     */
    private function pendingOrdersUrl(): string
    {
        try {
            return ReliableSitePendingOrdersPage::getUrl();
        } catch (\Throwable $e) {
            return url('/admin');
        }
    }
}
