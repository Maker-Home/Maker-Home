<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\HoursPeriod;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\Weekday;
use Illuminate\Http\Request;

/**
 * The rows of the form that sets weekly hours (docs/design.md ACC-16, MEM-3;
 * resources/views/admin/shared/hoursForm.blade.php), a plan's and an area's alike: one row for each
 * period, each with its day, when it opens and when it closes as typed, and Remove, under `hours` by the
 * row's place on the form. Saving sends every row not removed and not left blank, whole, as the server
 * takes them (setPlanHours, setAreaHours). The frontend checks no time: what was typed is sent as it is,
 * and the server's refusal, which names a period by its place in what was sent, is drawn beside the row
 * on the form it came from ({@see self::byRow()}).
 */
final class HoursInput
{
    /** The form's field that carries the rows, each by its place on the form. */
    public const string FIELD = 'hours';

    /** Each row's field of its day. */
    public const string DAY = 'dayOfWeek';

    /** Each row's field of when it opens, as `HH:MM`. */
    public const string OPENS = 'opens';

    /** Each row's field of when it closes, as `HH:MM`. */
    public const string CLOSES = 'closes';

    /** Each row's tick that takes it off. */
    public const string REMOVE = 'remove';

    /** What the page says where a row was sent with a day that is none of the seven. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /**
     * The rows the form draws: after a refused sending of this form, the rows as they were sent; otherwise
     * one for each period as the API answered them. Then one empty row, to add a period. Each row is keyed
     * by its place on the form, which its fields and a refusal of it name.
     *
     * @param  list<HoursPeriod>  $periods  The periods as the API answered them.
     * @param  ?array<mixed>  $sent  What the last sending of the form put back, its rows by their place on the form; null where it was not this form's.
     * @return array<int, array{dayOfWeek: string, opens: string, closes: string, remove: bool}>
     */
    public static function rows(array $periods, ?array $sent): array
    {
        $rows = [];
        if ($sent !== null) {
            foreach ($sent as $place => $row) {
                $row = is_array($row) ? $row : [];
                $drawn = ['dayOfWeek' => self::text($row, self::DAY), 'opens' => self::text($row, self::OPENS), 'closes' => self::text($row, self::CLOSES), 'remove' => ($row[self::REMOVE] ?? null) === '1'];
                if (is_int($place) && ! self::blank($drawn)) {
                    $rows[$place] = $drawn;
                }
            }
        } else {
            foreach ($periods as $period) {
                $rows[] = ['dayOfWeek' => $period->dayOfWeek instanceof Weekday ? $period->dayOfWeek->value : $period->dayOfWeek, 'opens' => $period->opens, 'closes' => $period->closes, 'remove' => false];
            }
        }
        $rows[$rows === [] ? 0 : max(array_keys($rows)) + 1] = ['dayOfWeek' => Weekday::Monday->value, 'opens' => '', 'closes' => '', 'remove' => false];

        return $rows;
    }

    /**
     * The periods to send, in the order of the form, each with the place on the form of the row it came
     * from; or a refusal for the page where a row names a day that is none of the seven. A row removed, or
     * with neither time typed, is not sent.
     *
     * @param  Request  $request  The form.
     * @return array{periods: list<array{dayOfWeek: Weekday, opens: string, closes: string}>, rows: list<int>}|Refusal
     */
    public static function read(Request $request): array|Refusal
    {
        $sent = $request->input(self::FIELD);
        $sent = is_array($sent) ? $sent : [];
        ksort($sent);
        $periods = [];
        $rows = [];
        $faults = [];
        foreach ($sent as $place => $row) {
            $row = is_array($row) ? $row : [];
            $opens = trim(self::text($row, self::OPENS));
            $closes = trim(self::text($row, self::CLOSES));
            if (($row[self::REMOVE] ?? null) === '1' || ($opens === '' && $closes === '')) {
                continue;
            }
            $day = Weekday::tryFrom(self::text($row, self::DAY));
            if ($day === null) {
                $faults[self::FIELD.'.'.$place.'.'.self::DAY] = 'Choose a day.';

                continue;
            }
            $periods[] = ['dayOfWeek' => $day, 'opens' => $opens, 'closes' => $closes];
            $rows[] = (int) $place;
        }
        if ($faults !== []) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOT_SENT, 'The frontend could not send a period whose day is none of the seven.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return ['periods' => $periods, 'rows' => $rows];
    }

    /**
     * The API's refusal with each period it names by its place in what was sent named instead by the
     * place on the form of the row it came from, so it is drawn beside that row.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<int>  $rows  The place on the form of each period sent, in the order sent.
     */
    public static function byRow(Refusal $refusal, array $rows): Refusal
    {
        $error = $refusal->error;
        $fields = [];
        foreach ($error->fields as $field => $words) {
            $named = preg_match('/^'.self::FIELD.'\.(\d+)\.(\w+)$/', (string) $field, $at) === 1 && isset($rows[(int) $at[1]])
                ? self::FIELD.'.'.$rows[(int) $at[1]].'.'.$at[2] : (string) $field;
            $fields[$named] = $words;
        }

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->heldUp, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }

    /**
     * One field of a row as text; empty where it is not text.
     *
     * @param  array<mixed>  $row  The row as sent.
     * @param  string  $field  The field.
     */
    private static function text(array $row, string $field): string
    {
        return is_string($row[$field] ?? null) ? $row[$field] : '';
    }

    /**
     * Whether a row sent back has neither time typed and is not removed, as the empty row is.
     *
     * @param  array{dayOfWeek: string, opens: string, closes: string, remove: bool}  $row  The row.
     */
    private static function blank(array $row): bool
    {
        return trim($row['opens']) === '' && trim($row['closes']) === '' && ! $row['remove'];
    }
}
