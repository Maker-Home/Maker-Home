<?php

declare(strict_types=1);

namespace App\Support\EventGround;

/**
 * What a registration lets its holder into, as an admin sends it (docs/design.md EVT-34): the places by
 * their public ids, checked for form and not yet found. {@see EventAccess} is what it names once each place
 * is found and reached by the caller.
 */
final readonly class EventAccessInput
{
    /**
     * @param  list<string>  $areaIds  The areas' public ids, each once.
     * @param  list<array{toolId: string, instructorFirst: bool}>  $tools  Each tool's public id, once, with whether it waits for an instructor first.
     * @param  int  $startsBeforeSeconds  How long before each meeting starts the window opens.
     * @param  int  $endsAfterSeconds  How long after each meeting ends the window closes.
     * @param  bool  $instructorFirstAtOutsideDoors  Whether an outside door waits for an instructor of the class.
     * @param  list<array{areaId: string, unlockSeconds: int}>  $unlockAreas  Each area whose door is kept unlocked by itself, one of `$areaIds`, once, with how long in seconds (EVT-39).
     */
    public function __construct(
        public array $areaIds,
        public array $tools,
        public int $startsBeforeSeconds,
        public int $endsAfterSeconds,
        public bool $instructorFirstAtOutsideDoors,
        public array $unlockAreas = [],
    ) {}
}
