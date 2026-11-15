<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Hardware\HardwareState;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\IntegrationKeys\KeyHealthFacts;

/**
 * What a piece of hardware's keys say of it at one moment (docs/design.md D38, INT-14), each worked out
 * when asked and none stored: where it stands, the key that works, and what was last heard through its
 * newest key.
 */
final readonly class HardwareFacts
{
    /**
     * @param  HardwareState  $state  Where it stands.
     * @param  ?IntegrationKey  $workingKey  Its key that works; null where none does.
     * @param  ?KeyHealthFacts  $heard  When it was last heard and what it said of itself, through its
     *                                  working key, or else its newest; null where it never had a key.
     * @param  ?\DateTimeImmutable  $heardSince  The moment its going quiet is counted from: its working
     *                                           key's last call, or its making where it never called;
     *                                           null where no key works.
     */
    public function __construct(
        public HardwareState $state,
        public ?IntegrationKey $workingKey,
        public ?KeyHealthFacts $heard,
        public ?\DateTimeImmutable $heardSince,
    ) {}
}
