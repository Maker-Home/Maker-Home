<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;

/**
 * Which runs a list keeps to (docs/design.md MIG-3): one source's, one state's, one type's, or every run.
 */
final readonly class ImportRunFilter
{
    /**
     * @param  ?string  $pluginId  The import source's public id; null for every source.
     * @param  ?ImportRunState  $state  The state; null for every state.
     * @param  ?ImportRunType  $type  The type; null for every type.
     */
    public function __construct(
        public ?string $pluginId = null,
        public ?ImportRunState $state = null,
        public ?ImportRunType $type = null,
    ) {}
}
