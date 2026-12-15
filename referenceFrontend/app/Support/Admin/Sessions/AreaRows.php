<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\CalendarArea;
use App\ApiClient\Omitted;
use App\ApiClient\RefusalCode;
use App\ApiClient\Session;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;

/**
 * The rows of the areas a session books, as a form draws and reads them (docs/design.md EVT-25;
 * admin.events.areas): each an area, and the part of the session it is held for, From and Until in the
 * organization's zone, both empty for the whole session. A part drawn from the session keeps the moments it
 * was drawn with. Every form that gives a session its areas reads them here, so each reads them alike: the
 * admin's session, Schedule a class, Ask to move and the offer's acceptance.
 */
final class AreaRows
{
    /** The cells of a row, as the form sends them. */
    public const array CELLS = ['areaId', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];

    /**
     * Rows as they were sent, each cell as text, by their place.
     *
     * @param  array<array-key, mixed>  $sent  The rows as sent; anything but arrays is left out.
     * @return array<int|string, array<string, string>>
     */
    public static function typed(array $sent): array
    {
        $rows = [];
        foreach ($sent as $place => $row) {
            if (is_array($row)) {
                $rows[$place] = array_map(static fn (string $cell): string => is_string($row[$cell] ?? null) ? $row[$cell] : '', array_combine(self::CELLS, self::CELLS));
            }
        }

        return $rows;
    }

    /**
     * A session's areas as the form draws them, the first first.
     *
     * @param  Session  $session  The session, as its whole answer gave it.
     * @param  OrganizationTime  $time  The organization's zone.
     * @return list<array<string, string>>
     */
    public static function ofEvent(Session $session, OrganizationTime $time): array
    {
        $areas = $session->areas ?? [];

        return array_map(static fn (CalendarArea $area): array => [
            'areaId' => $area->area->id,
            'startsAt' => $time->forField($area->startsAt),
            'endsAt' => $time->forField($area->endsAt),
            'shownStartsAt' => $area->startsAt?->format(\DateTimeInterface::ATOM) ?? '',
            'shownEndsAt' => $area->endsAt?->format(\DateTimeInterface::ATOM) ?? '',
        ], $areas);
    }

    /**
     * The areas a form offers: those the API listed, and each the session books already, which may be retired
     * since and is kept on it.
     *
     * @param  iterable<object{id: string, name: string}>  $listed  The areas offered.
     * @param  list<CalendarArea>  $booked  The areas the session drawn books; none for a new one.
     * @return array<string, string> Each area's name by its id.
     */
    public static function choices(iterable $listed, array $booked = []): array
    {
        $choices = [];
        foreach ($listed as $area) {
            $choices[$area->id] = $area->name;
        }
        foreach ($booked as $area) {
            $choices[$area->area->id] ??= $area->area->name;
        }

        return $choices;
    }

    /**
     * Some rows as the API takes them, each by the type the operation names: a row with no area and no time
     * is an empty row the form offered, and is left out.
     *
     * @template T of object
     *
     * @param  array<array-key, mixed>|scalar|null  $sent  The rows as sent: an array of arrays, or anything else for none.
     * @param  string  $prefix  The dotted path of the rows, which a fault names (`areas`).
     * @param  OrganizationTime  $time  Reads the times in the organization's zone.
     * @param  \Closure(string, \DateTimeImmutable|Omitted, \DateTimeImmutable|Omitted): T  $make  Makes one row of the operation's type from its area and its part.
     * @param  array<string, string>  $faults  The fields at fault, which a time that cannot be read, or an area not chosen, joins.
     * @return list<T>|ShownRefusal `unavailable` where the zone could not be read.
     */
    public static function read(mixed $sent, string $prefix, OrganizationTime $time, \Closure $make, array &$faults): array|ShownRefusal
    {
        $rows = [];
        foreach (self::typed(is_array($sent) ? $sent : []) as $place => $row) {
            $field = $prefix.'.'.$place;
            if ($row['areaId'] === '' && $row['startsAt'] === '' && $row['endsAt'] === '') {
                continue;
            }
            $starts = $time->fromFieldKeeping($row['startsAt'], $field.'.startsAt', $row['shownStartsAt']);
            $ends = $time->fromFieldKeeping($row['endsAt'], $field.'.endsAt', $row['shownEndsAt']);
            foreach ([$starts, $ends] as $read) {
                if ($read instanceof ShownRefusal && $read->knownCode() === RefusalCode::Unavailable) {
                    return $read;
                }
                if ($read instanceof ShownRefusal) {
                    $faults = [...$faults, ...$read->fields];
                }
            }
            if ($row['areaId'] === '') {
                $faults[$field.'.areaId'] = 'Choose an area, or remove the row.';

                continue;
            }
            if ($starts instanceof ShownRefusal || $ends instanceof ShownRefusal) {
                continue;
            }
            $rows[] = $make($row['areaId'], $starts ?? Omitted::Field, $ends ?? Omitted::Field);
        }

        return $rows;
    }

    /**
     * What a session's rows say, to tell whether they changed from the rows drawn: each area and its two
     * times as typed, in order.
     *
     * @param  array<array-key, mixed>|scalar|null  $sent  The rows as sent or drawn; anything but an array for none.
     */
    public static function signature(mixed $sent): string
    {
        $parts = [];
        foreach (self::typed(is_array($sent) ? $sent : []) as $row) {
            if ($row['areaId'] !== '' || $row['startsAt'] !== '' || $row['endsAt'] !== '') {
                $parts[] = $row['areaId'].'|'.$row['startsAt'].'|'.$row['endsAt'];
            }
        }

        return implode(';', $parts);
    }
}
