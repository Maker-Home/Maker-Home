<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\PublicId;

/**
 * Enough of a piece of hardware's key to name it and find it among the integration keys (docs/design.md
 * API-22, D38): never its text, which only the hardware is given.
 */
final readonly class HardwareKeySummary
{
    /**
     * @param  PublicId  $id  The key's id, as the integration keys name it.
     * @param  string  $publicId  The short public id that is part of the key, so that it can be named in a list or a log without being shown.
     */
    public function __construct(
        public PublicId $id,
        public string $publicId,
    ) {}

    /**
     * The answer for a key.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public static function of(IntegrationKey $key): self
    {
        return new self($key->publicId(), $key->short_code);
    }
}
