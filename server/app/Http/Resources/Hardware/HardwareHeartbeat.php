<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * When a piece of hardware was last heard from, and whether it has gone quiet (docs/design.md INT-14,
 * D38). It is heard whenever it calls with its key, a call stamped at most once a minute.
 */
final readonly class HardwareHeartbeat
{
    /**
     * @param  ?\DateTimeInterface  $lastHeardAt  When it last called with its key, stamped at most once a minute; null where it never did.
     * @param  bool  $connected  True while it holds a live connection open. Always false: no live connection is built yet, and the hardware is heard through its plain calls.
     * @param  int  $expectedEverySeconds  How often its kind is expected to be heard from at least.
     * @param  bool  $quiet  True where it works and has not been heard from for longer than it is expected to be, and the minute a stamp may lag. Derived.
     */
    public function __construct(
        public ?\DateTimeInterface $lastHeardAt,
        public bool $connected,
        public int $expectedEverySeconds,
        public bool $quiet,
    ) {}
}
