<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Contracts\Notifications\NotificationReason;
use App\Services\Billing\ChargeableMethods;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * Whether a payer told they hold no saved method that can be charged before a renewal still holds none
 * (docs/design.md PAY-20, R669, NTF-4): a payer who saved one meanwhile is told nothing.
 */
final readonly class NoSavedMethodReason implements NotificationReason
{
    /**
     * @param  ChargeableMethods  $chargeable  Whether the payer's saved method can be charged.
     */
    public function __construct(private ChargeableMethods $chargeable) {}

    /**
     * Whether the payer is on file and still holds no saved method that can be charged.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  Its values, the payer's id among them.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        return $this->chargeable->lacksOne($target->parameters['subjectId'] ?? '');
    }
}
