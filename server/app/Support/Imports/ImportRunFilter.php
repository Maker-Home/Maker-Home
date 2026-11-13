<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportRunState;

/**
 * Which runs a list keeps to (docs/design.md MIG-3): one source's, one state's, or every run.
 */
final readonly class ImportRunFilter
{
    /**
     * @param  ?string  $providerId  The import source's public id; null for every source.
     * @param  ?ImportRunState  $state  The state; null for every state.
     */
    public function __construct(
        public ?string $providerId = null,
        public ?ImportRunState $state = null,
    ) {}
}
