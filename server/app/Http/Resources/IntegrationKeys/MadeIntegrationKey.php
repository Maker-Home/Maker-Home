<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Support\IntegrationKeys\KeyHealthFacts;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\IntegrationKeys\MadeKey;

/**
 * A key just made or replaced, with its text (docs/design.md API-22): the one answer that ever carries
 * the key.
 */
final readonly class MadeIntegrationKey
{
    /**
     * @param  IntegrationKey  $integrationKey  The key.
     * @param  string  $key  The key. At least 128 random bits, behind a fixed prefix and the public id. Shown this once and never again.
     */
    public function __construct(
        public IntegrationKey $integrationKey,
        #[\SensitiveParameter] public string $key,
    ) {}

    /**
     * The answer for a key just made or replaced.
     *
     * @param  MadeKey  $made  The key and its text.
     * @param  KeyHealthFacts  $health  When it last called and whether it is quiet.
     * @param  KeyStanding  $standing  Whether it is accepted, what it holds, and whether it outlives its maker.
     */
    public static function of(MadeKey $made, KeyHealthFacts $health, KeyStanding $standing): self
    {
        return new self(IntegrationKey::of($made->key, $health, $standing), $made->text->text());
    }
}
