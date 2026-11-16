<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Notifications\NotificationReason;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a message asking a person to save a method should still go (docs/design.md PAY-49,
 * NTF-4): the request it names still asks, so a person who saved one is not asked again, and a person
 * whose memberships are all canceled or ended is not asked for them.
 */
final readonly class MethodRequestStillWaiting implements NotificationReason
{
    /**
     * @param  MethodRequests  $requests  Whether the request waits.
     */
    public function __construct(private MethodRequests $requests) {}

    /**
     * Whether the request the message names still asks.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the request's id among the values.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $request = $this->requests->find($target->parameters['requestId'] ?? '');

        return $request !== null && $this->requests->stillAsks($request);
    }
}
