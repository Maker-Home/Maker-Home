<?php

declare(strict_types=1);

namespace App\Services\Claims;

use App\Contracts\Notifications\NotificationReason;
use App\Contracts\People\SignInAddresses;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a claim is still worth telling of as its notice goes (docs/design.md NTF-4, NTF-9): the
 * person still signs in here. It reads, and writes nothing.
 */
final readonly class ClaimStillStands implements NotificationReason
{
    /**
     * @param  SignInAddresses  $signInAddresses  Whether the person signs in here.
     */
    public function __construct(private SignInAddresses $signInAddresses) {}

    /**
     * Whether the person told still signs in here.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient and the values.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $person = $target->recipient->person;

        return $person !== null && $this->signInAddresses->of($person) !== null;
    }
}
