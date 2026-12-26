<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Support\Contract\Example;

/**
 * What turning a group of notifications on or off for the whole organization changed, as the API gives it
 * (NTF-1, MIG-42): a group is a shortcut over the notifications in it that have a switch.
 */
#[Example(['changed' => 4])]
final readonly class NotificationGroupChange
{
    /**
     * @param  int  $changed  How many of the group's notifications were turned; none where each already stood so.
     */
    public function __construct(
        public int $changed,
    ) {}
}
