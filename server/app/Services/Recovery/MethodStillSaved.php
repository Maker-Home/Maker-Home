<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\NotificationReason;
use App\Services\Payments\PaymentMethods;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a message saying a method was saved should still go (docs/design.md R568, NTF-4): the
 * method it names is still the saved one, so a person who removed it since is not told it is saved.
 */
final readonly class MethodStillSaved implements NotificationReason
{
    /**
     * @param  PaymentMethods  $methods  The method, as it stands.
     */
    public function __construct(private PaymentMethods $methods) {}

    /**
     * Whether the method the message names is still saved.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the method's id among the values.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $method = $this->methods->find($target->parameters['methodId'] ?? '');

        return $method !== null && $method->saved_at !== null && $method->ended_at === null;
    }
}
