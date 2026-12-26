<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Http\Resources\IntegrationKeys\KeyAllowedNetworks;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a piece of hardware's key to name it and find it among the integration keys (API-22,
 * HW-3): never its text, which is shown once, when it is made or replaced.
 */
#[Example(['id' => 'Bs5kD8tL', 'publicId' => 'Hn6bT2sW', 'name' => 'Front door reader'])]
final readonly class HardwareKeySummary
{
    /**
     * @param  PublicId  $id  The key's id, as the integration keys name it.
     * @param  string  $publicId  The short public id that is part of the key, so that it can be named in a list or a log without being shown.
     * @param  string  $name  What the key is called.
     * @param  ?KeyAllowedNetworks  $allowedNetworks  Where the key may be used from; null where it may be used from anywhere.
     */
    public function __construct(
        public PublicId $id,
        public string $publicId,
        public string $name,
        public ?KeyAllowedNetworks $allowedNetworks,
    ) {}

    /**
     * The answer for a key.
     */
    public static function of(IntegrationKey $key): self
    {
        $networks = $key->allowedNetworks();

        return new self($key->publicId(), $key->short_code, $key->name, $networks === null ? null : KeyAllowedNetworks::of($networks));
    }
}
