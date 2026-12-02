<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * One delivery of a message about a registration (docs/design.md EVT-46, MSG-8): a notice the message sent,
 * to whom, on which channel, and where it stands. It names no address and no number.
 */
final readonly class RegistrationMessageDelivery
{
    /**
     * @param  ?Reference  $recipient  Who it went to; null for a person no longer on record.
     * @param  Channel  $channel  The channel it went on.
     * @param  MessageState  $state  Where it stands: waiting, sent, delivered, bounced or failed.
     * @param  ?\DateTimeInterface  $sentAt  When a transport took it; null until one did.
     */
    public function __construct(
        #[References('person')] public ?Reference $recipient,
        public Channel $channel,
        public MessageState $state,
        public ?\DateTimeInterface $sentAt,
    ) {}
}
