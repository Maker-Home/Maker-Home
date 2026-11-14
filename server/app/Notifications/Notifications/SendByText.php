<?php

declare(strict_types=1);

namespace App\Notifications\Notifications;

use App\Enums\Notifications\Channel;
use App\Services\Notifications\MessageDelivery;
use App\Support\Notifications\Recipient;

/**
 * The channel class of a text to a person's phone (docs/design.md NTF-2, MSG-1, MSG-9): Laravel's notification system hands it
 * a {@see CatalogueNotification}, and it hands the message to {@see MessageDelivery}, which records it,
 * gives it to the transport and falls back when it fails.
 */
final readonly class SendByText
{
    /**
     * @param  MessageDelivery  $delivery  Records and carries each message.
     */
    public function __construct(private MessageDelivery $delivery) {}

    /**
     * Send one notification on this channel.
     *
     * @param  Recipient  $notifiable  The recipient.
     * @param  CatalogueNotification  $notification  The notification.
     */
    public function send(Recipient $notifiable, CatalogueNotification $notification): void
    {
        $this->delivery->deliver(Channel::Text, $notifiable, $notification);
    }
}
