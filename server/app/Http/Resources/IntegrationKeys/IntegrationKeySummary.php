<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\PublicId;

/**
 * An integration key named in another record's answer (docs/design.md D38, API-22), as the key that did
 * an act the record keeps: its id and its name together, never its text.
 */
final readonly class IntegrationKeySummary
{
    /**
     * @param  PublicId  $id  The key's id, as the integration keys name it.
     * @param  string  $name  What the key is called.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a key, revoked or not.
     *
     * @param  IntegrationKey  $key  The key, saved.
     */
    public static function of(IntegrationKey $key): self
    {
        return new self($key->publicId(), $key->name);
    }
}
