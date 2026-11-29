<?php

declare(strict_types=1);

namespace App\Jobs\Access;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Access\UnlockAnnouncements;
use App\Services\Hardware\HardwareChanges;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Tells the hardware at one place that what it is kept unlocked until changes now (docs/design.md HW-7,
 * EVT-39, HW-16): `hardware.changed` for each piece located there, naming `unlockedUntil` and
 * `unlockedFor`. It is queued for the moment of the change, and holds no state: what is unlocked is worked
 * out again at the piece's read. Run twice, it announces twice, which costs two reads.
 */
final class AnnounceHardwareChanged extends QueuedJob
{
    /**
     * @param  int  $placeKey  The area's row key, or the tool's.
     * @param  bool  $atTool  Whether the place is a tool.
     */
    public function __construct(
        public readonly int $placeKey,
        public readonly bool $atTool,
    ) {}

    /**
     * Announce.
     *
     * @param  HardwareChanges  $changes  Announces to the hardware there.
     * @param  ConnectionResolverInterface  $connections  The transaction the announcements are written in.
     */
    public function handle(HardwareChanges $changes, ConnectionResolverInterface $connections): void
    {
        $connections->connection()->transaction(function () use ($changes): void {
            $changes->announceAtPlaces($this->atTool ? [] : [$this->placeKey], $this->atTool ? [$this->placeKey] : [], UnlockAnnouncements::FIELDS);
        });
    }
}
