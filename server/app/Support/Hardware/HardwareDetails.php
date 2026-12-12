<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Hardware\HardwareState;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\IntegrationKeys\KeyHealthDetails;

/**
 * What a piece of hardware's keys say of it at one moment (docs/design.md D38, INT-14), each worked out
 * when asked and none stored: where it stands, the key that works, and when it was last seen through its
 * newest key, with the software it said it runs.
 */
final readonly class HardwareDetails
{
    /**
     * @param  HardwareState  $state  Where it stands.
     * @param  ?IntegrationKey  $workingKey  Its key that works; null where none does.
     * @param  ?KeyHealthDetails  $seen  When it was last seen and what it said of itself, through its
     *                                   working key, or else its newest; null where it never had a key.
     */
    public function __construct(
        public HardwareState $state,
        public ?IntegrationKey $workingKey,
        public ?KeyHealthDetails $seen,
    ) {}
}
