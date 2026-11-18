<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\Notifications\NotificationReason;
use App\Models\Closures\Closure;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a notice of a closure declared should still go (docs/design.md EVT-27, NTF-4): the closure
 * it names is on record and not lifted, read at the moment each message is sent. So a page sent late, or
 * again, never tells anyone "closed" once the closure is lifted, and "open again" stays the last word.
 */
final readonly class ClosureStillDeclared implements NotificationReason
{
    /** The parameter that names the closure, by its public id. */
    public const string CLOSURE = 'closureId';

    /**
     * Whether the closure the message names is still declared.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the closure's id among the values.
     */
    #[\Override]
    public function stillHolds(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $closureId = $target->parameters[self::CLOSURE] ?? null;

        return $closureId !== null && Closure::query()->where('public_id', $closureId)->whereNull('lifted_at')->exists();
    }
}
