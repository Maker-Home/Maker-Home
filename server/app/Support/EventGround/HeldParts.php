<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Services\Access\AccessDecision;
use App\Services\Events\EventUnlocks;
use App\Support\Areas\AreaTreeSql;
use App\Support\Events\MeetingSpan;

/**
 * The one rule of which part of a meeting holds a place (docs/design.md EVT-25, EVT-34, EVT-39, P5, P6),
 * in a PHP form for the decider ({@see AccessDecision}) and a SQL form for the unlock ({@see EventUnlocks}),
 * so both answer alike. A row of a meeting's areas holds a place when the row's area is in the place's
 * chain: the place itself, or an area it sits inside, a tool's chain being its area's. For each meeting the
 * spans a place is held for are those rows' parts, each row's own span, its part or else the whole meeting;
 * and the meeting's own span where no row holds the place. So a door above every area named keeps the whole
 * meeting, an area's door its part, and a tool, or an area inside a named area, that area's part. Nothing
 * is stored.
 */
final class HeldParts
{
    /**
     * The spans each meeting holds a place for.
     *
     * @param  list<MeetingSpan>  $meetings  The meetings, the first first.
     * @param  array<int, list<array{areaKey: int, span: MeetingSpan}>>  $heldParts  Each meeting's rows by its index into `$meetings`: each row's area and the span it is held for.
     * @param  list<int>  $chainKeys  The row keys of the place's chain: the area and every area above it, or the tool's area's; empty for a place in no area.
     * @return array<int, list<MeetingSpan>> By the meeting's index, each meeting at least its own span or its rows'.
     */
    public static function spans(array $meetings, array $heldParts, array $chainKeys): array
    {
        $spans = [];
        foreach ($meetings as $index => $meeting) {
            $held = array_values(array_map(
                static fn (array $row): MeetingSpan => $row['span'],
                array_filter($heldParts[$index] ?? [], static fn (array $row): bool => in_array($row['areaKey'], $chainKeys, true)),
            ));
            $spans[$index] = $held === [] ? [$meeting] : $held;
        }

        return $spans;
    }

    /**
     * The SQL condition that a row of a meeting's areas holds a place.
     *
     * @param  literal-string  $rowAreaColumn  The row's area column, qualified, such as `event_meeting_areas.area_id`. Written by the code, never sent.
     * @param  literal-string  $placeArea  The column, or a statement giving one row key, of the place's area: an area's own, a tool's area. Written by the code, never sent.
     * @return literal-string
     */
    public static function holdsSql(string $rowAreaColumn, string $placeArea): string
    {
        return AreaTreeSql::inChainOf($rowAreaColumn, $placeArea);
    }
}
