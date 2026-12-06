<?php

declare(strict_types=1);

namespace App\Services\Tools;

/**
 * Which tools the list of tools keeps (docs/design.md ACC-29, ACC-12, ADM-1), as the list and a tool's place
 * in it both take it ({@see ToolList}): each filter optional, each narrowing the caller's reach and never
 * widening it.
 */
final readonly class ToolListFilters
{
    /**
     * @param  ?string  $areaId  Only the tools in this area and in every area inside it, by its id; null for any.
     * @param  ?bool  $inService  Only the tools in service, or only those out of it; null for both.
     * @param  bool  $retired  Only the tools retired; false for only those not retired.
     */
    public function __construct(
        public ?string $areaId = null,
        public ?bool $inService = null,
        public bool $retired = false,
    ) {}
}
