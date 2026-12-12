<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\PathRecordResolver;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;

/**
 * Resolves `toolId` or `areaId` in a path (docs/design.md SEC-10, ACC-29): a tool or an area by its
 * public id, retired or not, so a retired one is still read and retiring it again answers as the first
 * time did. Whether the caller may reach it is the permission function's, asked next, and an area's
 * steward is answered not found for a record outside their area.
 */
final readonly class PlacePathResolver implements PathRecordResolver
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  Areas  $areas  The areas.
     * @param  string  $parameter  Which of the two this resolver resolves: `toolId` or `areaId`.
     */
    public function __construct(
        private Tools $tools,
        private Areas $areas,
        private string $parameter,
    ) {}

    /**
     * The record an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     *
     * @throws \LogicException For a parameter that is neither, which the service provider never registers.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Tool|Area|null
    {
        return match ($this->parameter) {
            'toolId' => $this->tools->record($value),
            'areaId' => $this->areas->record($value),
            default => throw new \LogicException("No place is named by {$this->parameter}."),
        };
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
