<?php

declare(strict_types=1);

namespace App\Services\Shops;

use App\Contracts\PathRecordResolver;
use App\Models\Areas\Area;
use App\Models\Shops\Shop;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;

/**
 * Resolves `shopId`, `toolId` or `areaId` in a path (docs/design.md SEC-10, ACC-29): a shop, a tool or an
 * area by its public id, retired or not, so a retired one is still read and retiring it again answers as
 * the first time did. Whether the caller may reach it is the permission function's, asked next, and a
 * shop steward is answered not found for another shop's.
 */
final readonly class PlacePathResolver implements PathRecordResolver
{
    /**
     * @param  Shops  $shops  The shops.
     * @param  Tools  $tools  The tools.
     * @param  Areas  $areas  The areas.
     * @param  string  $parameter  Which of the three this resolver resolves: `shopId`, `toolId` or `areaId`.
     */
    public function __construct(
        private Shops $shops,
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
     * @throws \LogicException For a parameter that is none of the three, which the service provider never registers.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Shop|Tool|Area|null
    {
        return match ($this->parameter) {
            'shopId' => $this->shops->record($value),
            'toolId' => $this->tools->record($value),
            'areaId' => $this->areas->record($value),
            default => throw new \LogicException("No place is named by {$this->parameter}."),
        };
    }
}
