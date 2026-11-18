<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Contracts\Notifications\NotificationReason;
use App\Services\Payments\PaymentMethods;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * Whether a saved card announced as running out before a renewal, or as run out, is still the one charged
 * (docs/design.md PAY-20, NTF-4): a card replaced or removed meanwhile tells nothing.
 */
final readonly class CardExpiringReason implements NotificationReason
{
    /**
     * @param  PaymentMethods  $methods  The saved card.
     */
    public function __construct(private PaymentMethods $methods) {}

    /**
     * Whether the card is still a saved one that has not ended.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  Its values, the card's id among them.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $method = $this->methods->find($target->parameters['subjectId'] ?? '');

        return $method !== null && $method->saved_at !== null && $method->ended_at === null;
    }
}
