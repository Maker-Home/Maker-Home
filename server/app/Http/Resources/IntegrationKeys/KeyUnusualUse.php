<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\IntegrationKeys\UnusualKeyUse;
use App\Support\Contract\Example;

/**
 * One unusual use of an integration key (SEC-28, PRM-12): what was counted, where or on
 * which day, and when, as the security event about the key recorded it.
 */
#[Example(['type' => 'newAddress', 'address' => '203.0.113.7', 'day' => null, 'at' => '2030-05-04T18:30:00Z'])]
final readonly class KeyUnusualUse
{
    /**
     * @param  UnusualKeyUse  $type  What was counted.
     * @param  ?string  $address  The address the key called from, an IPv6 address by its /64, as a rate limit counts it. Null for a volume.
     * @param  ?string  $day  The UTC day whose calls were far above the key's norm, as YYYY-MM-DD. Null for an address.
     * @param  \DateTimeInterface  $at  When it was first counted.
     */
    public function __construct(
        public UnusualKeyUse $type,
        public ?string $address,
        public ?string $day,
        public \DateTimeInterface $at,
    ) {}
}
