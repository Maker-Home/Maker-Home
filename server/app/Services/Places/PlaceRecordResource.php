<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\NamedReadPathRecordResource;
use App\Http\Controllers\Api\Areas\ChangeArea;
use App\Http\Controllers\Api\Areas\ReadArea;
use App\Http\Controllers\Api\Areas\RetireArea;
use App\Http\Controllers\Api\Tools\ReadTool;
use App\Http\Resources\Areas\AccessArea;
use App\Http\Resources\Tools\Tool as ToolResource;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * A tool or an area as its read gives it to the caller, built again under its row's lock, for the check of a
 * write's `If-Match` (API-26, ACC-29): what {@see ReadTool} and
 * {@see ReadArea} answer, and nothing to a caller without the permission either read declares on its route
 * ({@see ReadPermission}), whom the read would refuse, and who so drew no version: a key that may manage tools
 * and not see them sets their age lines with no tag. A change of an area and its retiring may move areas,
 * so for those two the lock of the tree of areas is taken first, as their own code takes it, before the area's
 * row.
 */
final readonly class PlaceRecordResource implements NamedReadPathRecordResource
{
    /** The path parameter that names a tool. */
    public const string TOOL = 'toolId';

    /** The path parameter that names an area. */
    public const string AREA = 'areaId';

    /**
     * @param  PlaceResources  $resources  The reads' answers.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the place's read declares.
     * @param  string  $parameter  Which of the two it answers: {@see self::TOOL} or {@see self::AREA}.
     * @param  Areas  $areas  The lock of the tree of areas.
     * @param  Request  $request  The write's request, whose route says whether it may move areas.
     */
    public function __construct(
        private PlaceResources $resources,
        private ReadPermission $reads,
        private string $parameter,
        private Areas $areas,
        private Request $request,
    ) {}

    /**
     * The read of the place it answers: {@see ReadTool} or {@see ReadArea}.
     *
     * @return class-string
     */
    #[\Override]
    public function read(): string
    {
        return $this->parameter === self::TOOL ? ReadTool::class : ReadArea::class;
    }

    /**
     * Lock the tool or the area the path names, and answer it as its read would; nothing where the read would
     * refuse the caller its permission.
     *
     * @param  ResolvedPath  $path  The path's records, the place among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another change of the areas holds their tree past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ToolResource|AccessArea|null
    {
        $named = $path->records[$this->parameter] ?? null;
        if ($named instanceof Tool) {
            if (! $this->reads->isGranted($caller, ReadTool::class)) {
                return null;
            }
            $locked = Tool::query()->whereKey($named->id)->lockForUpdate()->first();

            return $locked === null ? null : $this->resources->tool($locked, $caller);
        }
        if ($named instanceof Area) {
            if (! $this->reads->isGranted($caller, ReadArea::class)) {
                return null;
            }
            $route = $this->request->route();
            if ($route instanceof Route && in_array($route->getControllerClass(), [ChangeArea::class, RetireArea::class], true)) {
                $this->areas->lockTree();
            }
            $locked = Area::query()->whereKey($named->id)->lockForUpdate()->first();

            return $locked === null ? null : $this->resources->area($locked, $caller);
        }

        return null;
    }
}
