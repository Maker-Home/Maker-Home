<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Models\IntegrationKeys\IntegrationKey;

/**
 * A key just made or replaced, with its text (docs/design.md API-22): the one moment the text exists
 * outside the caller's hands.
 */
final readonly class MadeKey
{
    /**
     * @param  IntegrationKey  $key  The key, saved.
     * @param  KeyText  $text  Its text, to be shown this once.
     */
    public function __construct(
        public IntegrationKey $key,
        public KeyText $text,
    ) {}
}
