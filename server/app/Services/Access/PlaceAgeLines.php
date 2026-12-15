<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessAgeLines;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\AgeLine;
use App\Models\Areas\Area;
use App\Models\Areas\AreaAgeLine;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolAgeLine;
use App\Services\Sessions\AgeLineCheck;
use App\Support\Access\AgeLineInForce;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use App\Support\Sessions\AgeLines;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The age lines of tools and areas (docs/design.md AGE-4, PRM-13): the one place a tool's lines and an
 * area's are set, and the one reading of the lines in force at each. Who may set them is the permission
 * function's, so a steward sets them for their own area, the areas inside it and their tools; each change
 * of a line is a change of a record, in the audit trail.
 *
 * The lines are sent whole, one for a band at most and {@see MOST} at most, each named by the age its band
 * starts at, as the bands are set at the moment they are given ({@see AgeLineCheck}). A band left out is
 * given no line and reads alone. Setting takes the tool or the area for update, so two settings take turns,
 * and a line that does not change is not written. A retired tool or area takes no lines.
 *
 * A line on an area holds for everything inside it, as a mark does (ACC-12): the line in force at a place
 * is the strictest of its own and of each area above it, not at all before with a guardian before alone,
 * the nearest area where two are equally strict. Nothing is copied down: it is worked out when asked (P6),
 * in two statements however deep the areas go once the chain is read. Until the migration that adds the
 * tables has run ({@see AgeLineTables}), every band reads alone, and setting lines is refused as unavailable.
 *
 * A new tool or area starts from each band's default line (AGE-3, PRM-13, {@see AgeLineCheck::defaults()}):
 * the defaults are copied into its own lines when it is made, and are its own from then, changed as any
 * other. A change of a default later changes no tool or area already made.
 */
final readonly class PlaceAgeLines implements AccessAgeLines
{
    /** The most lines one tool or one area is given, as a program's limit. */
    public const int MOST = 20;

    /** The input field the lines are sent in, which a refusal names with each line's place in it. */
    public const string FIELD = 'ageLines';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  AgeLineCheck  $check  Checks each line against the bands as set now, and reads every band.
     * @param  AgeLineTables  $tables  Whether the tables are there yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AgeLineCheck $check,
        private AgeLineTables $tables,
    ) {}

    /**
     * Set a tool's lines whole. The caller has its actor set.
     *
     * @param  Tool  $tool  The tool the path named.
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  The lines as sent, {@see MOST} at most.
     * @return Tool|Refusal The tool, or a refusal with code `unavailable` while the tables are not there yet, `notFound` for a tool that is retired, or `ageBandUnknown` or `invalidArgument` from {@see AgeLineCheck}, naming `ageLines.<its place>.fromAge`.
     */
    public function setForTool(Tool $tool, array $lines): Tool|Refusal
    {
        if (! $this->tables->isThere()) {
            return self::notYet();
        }

        return $this->connections->connection()->transaction(function () use ($tool, $lines): Tool|Refusal {
            $locked = Tool::query()->whereKey($tool->id)->lockForUpdate()->first();
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $checked = $this->check->check($lines, self::FIELD);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            self::setRows(
                ToolAgeLine::query()->where('tool_id', $locked->id)->orderBy('id')->lockForUpdate()->get()->all(),
                $checked,
                static fn (int $fromAge, AgeLine $line): ToolAgeLine => new ToolAgeLine(['tool_id' => $locked->id, 'from_age' => $fromAge, 'line' => $line]),
            );

            return $locked;
        });
    }

    /**
     * Set an area's lines whole. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  The lines as sent, {@see MOST} at most.
     * @return Area|Refusal The area, or a refusal with code `unavailable` while the tables are not there yet, `notFound` for an area that is retired, or `ageBandUnknown` or `invalidArgument` from {@see AgeLineCheck}, naming `ageLines.<its place>.fromAge`.
     */
    public function setForArea(Area $area, array $lines): Area|Refusal
    {
        if (! $this->tables->isThere()) {
            return self::notYet();
        }

        return $this->connections->connection()->transaction(function () use ($area, $lines): Area|Refusal {
            $locked = Area::query()->whereKey($area->id)->lockForUpdate()->first();
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $checked = $this->check->check($lines, self::FIELD);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            self::setRows(
                AreaAgeLine::query()->where('area_id', $locked->id)->orderBy('id')->lockForUpdate()->get()->all(),
                $checked,
                static fn (int $fromAge, AgeLine $line): AreaAgeLine => new AreaAgeLine(['area_id' => $locked->id, 'from_age' => $fromAge, 'line' => $line]),
            );

            return $locked;
        });
    }

    /**
     * Give a tool just made each band's default line, inside the caller's transaction. A default of alone
     * needs no row. Until the tables are there, nothing is written.
     *
     * @param  Tool  $tool  The tool, saved.
     */
    public function startTool(Tool $tool): void
    {
        if (! $this->tables->isThere()) {
            return;
        }
        self::setRows([], $this->startingLines(), static fn (int $fromAge, AgeLine $line): ToolAgeLine => new ToolAgeLine(['tool_id' => $tool->id, 'from_age' => $fromAge, 'line' => $line]));
    }

    /**
     * Give an area just made each band's default line, inside the caller's transaction. A default of alone
     * needs no row. Until the tables are there, nothing is written.
     *
     * @param  Area  $area  The area, saved.
     */
    public function startArea(Area $area): void
    {
        if (! $this->tables->isThere()) {
            return;
        }
        self::setRows([], $this->startingLines(), static fn (int $fromAge, AgeLine $line): AreaAgeLine => new AreaAgeLine(['area_id' => $area->id, 'from_age' => $fromAge, 'line' => $line]));
    }

    /**
     * The line in force for every band at a place, youngest first.
     *
     * @param  Tool|Area  $place  The tool or the area, saved.
     * @param  ?AreaChain  $chain  The chain already read where the caller has it: the tool's area and every area above it, empty for a tool in no area, or the area and every area above it. Null reads it.
     * @return list<AgeLineInForce>
     */
    #[\Override]
    public function listLines(Tool|Area $place, ?AreaChain $chain = null): array
    {
        $chain ??= match (true) {
            $place instanceof Area => $place->chain(),
            $place->area_id === null || $place->area === null => new AreaChain([]),
            default => $place->area->chain(),
        };
        $above = $place instanceof Tool ? $chain->areas : array_slice($chain->areas, 1);
        $own = [];
        $byArea = [];
        if ($this->tables->isThere()) {
            if ($place instanceof Tool) {
                foreach (ToolAgeLine::query()->where('tool_id', $place->id)->get()->all() as $row) {
                    $own[$row->from_age] = $row->line;
                }
            }
            $areaKeys = array_map(static fn (Area $area): int => $area->id, $chain->areas);
            if ($areaKeys !== []) {
                foreach (AreaAgeLine::query()->whereIn('area_id', $areaKeys)->get()->all() as $row) {
                    if ($place instanceof Area && $row->area_id === $place->id) {
                        $own[$row->from_age] = $row->line;

                        continue;
                    }
                    $byArea[$row->area_id][$row->from_age] = $row->line;
                }
            }
        }
        $inForce = [];
        foreach ($this->check->forEveryBand(new AgeLines($own)) as ['band' => $band, 'line' => $line]) {
            $strictest = $line;
            $from = null;
            foreach ($above as $area) {
                $theirs = $byArea[$area->id][$band->from] ?? AgeLine::Alone;
                if ($theirs->isStricterThan($strictest)) {
                    $strictest = $theirs;
                    $from = $area;
                }
            }
            $inForce[] = new AgeLineInForce($band, $line, $strictest, $from);
        }

        return $inForce;
    }

    /**
     * Each band's default line that is not alone: the rows a new tool or area starts with.
     */
    private function startingLines(): AgeLines
    {
        return new AgeLines(array_filter($this->check->defaults()->all(), static fn (AgeLine $line): bool => $line !== AgeLine::Alone));
    }

    /**
     * The refusal of a setting made before the migration that adds the tables has run.
     */
    private static function notYet(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "You can't change age lines until the update finishes.", 'The migration that adds tool_age_lines and area_age_lines has not run.');
    }

    /**
     * Set a place's rows whole: each band given its line, and each other band's row removed, so that it
     * reads alone. A line that does not change is not written.
     *
     * @template TRow of ToolAgeLine|AreaAgeLine
     *
     * @param  array<int, TRow>  $rows  The place's rows, taken for update.
     * @param  AgeLines  $lines  The lines it has from now.
     * @param  \Closure(int, AgeLine): TRow  $made  A new row for a band, from the age it starts at, and its line.
     */
    private static function setRows(array $rows, AgeLines $lines, \Closure $made): void
    {
        $given = $lines->all();
        foreach ($rows as $row) {
            $line = $given[$row->from_age] ?? null;
            unset($given[$row->from_age]);
            if ($line === null) {
                $row->delete();

                continue;
            }
            $row->line = $line;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($given as $fromAge => $line) {
            $made($fromAge, $line)->save();
        }
    }
}
