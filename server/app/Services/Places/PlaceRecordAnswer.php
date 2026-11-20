<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Areas\ReadArea;
use App\Http\Controllers\Api\Tools\ReadTool;
use App\Http\Resources\Areas\AccessArea;
use App\Http\Resources\Tools\Tool as ToolAnswer;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A tool or an area as its read gives it to the caller, built again under its row's lock, for the check of a
 * write's `If-Match` (docs/design.md API-26, ACC-29): what {@see ReadTool} and
 * {@see ReadArea} answer, and nothing to a caller without the permission either read declares on its route
 * ({@see ReadPermission}), whom the read would refuse, and who so drew no version: a key that may manage tools
 * and not see them sets their age lines with no tag.
 */
final readonly class PlaceRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a tool. */
    public const string TOOL = 'toolId';

    /** The path parameter that names an area. */
    public const string AREA = 'areaId';

    /**
     * @param  PlaceAnswers  $answers  The reads' answers.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the place's read declares.
     * @param  string  $parameter  Which of the two it answers: {@see self::TOOL} or {@see self::AREA}.
     */
    public function __construct(
        private PlaceAnswers $answers,
        private ReadPermission $reads,
        private string $parameter,
    ) {}

    /**
     * Lock the tool or the area the path names, and answer it as its read would; nothing where the read would
     * refuse the caller its permission.
     *
     * @param  ResolvedPath  $path  The path's records, the place among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ToolAnswer|AccessArea|null
    {
        $named = $path->records[$this->parameter] ?? null;
        if ($named instanceof Tool) {
            if (! $this->reads->holds($caller, ReadTool::class)) {
                return null;
            }
            $locked = Tool::query()->whereKey($named->id)->lockForUpdate()->first();

            return $locked === null ? null : $this->answers->tool($locked, $caller);
        }
        if ($named instanceof Area) {
            if (! $this->reads->holds($caller, ReadArea::class)) {
                return null;
            }
            $locked = Area::query()->whereKey($named->id)->lockForUpdate()->first();

            return $locked === null ? null : $this->answers->area($locked, $caller);
        }

        return null;
    }
}
