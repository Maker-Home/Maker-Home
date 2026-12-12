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
 * resources/views/admin/shared/hoursRows.blade.php), a plan's and an area's alike: one row for each
 * period, each with its day, when it opens and when it closes as typed, under `hours` by the row's place
 * on the form; a row removed is not sent. Saving sends every row not left blank, whole, as the server
 * takes them (a plan's field `hours`, setAreaHours). The frontend checks no time: what was typed is
 * sent as it is,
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

    /** What the page says where a row was sent with a day that is none of the seven. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /**
     * The rows the form draws (<x-repeater>): after a refused sending of this form, or a press of Add or
     * Remove, the rows as they were sent, an empty one among them; otherwise one for each period as the API
     * answered them. Each row is keyed by its place on the form, which its fields and a refusal of it
     * name. Where there are none, the list draws one empty row.
     *
     * @param  list<HoursPeriod>  $periods  The periods as the API answered them.
     * @param  ?array<mixed>  $sent  What the last sending of the form put back, its rows by their place on the form; null where it was not this form's.
     * @return array<int, array{dayOfWeek: string, opens: string, closes: string}>
     */
    public static function rows(array $periods, ?array $sent): array
    {
        $rows = [];
        if ($sent !== null) {
            foreach ($sent as $place => $row) {
                $row = is_array($row) ? $row : [];
                if (is_int($place)) {
                    $rows[$place] = ['dayOfWeek' => self::text($row, self::DAY) === '' ? Weekday::Monday->value : self::text($row, self::DAY), 'opens' => self::text($row, self::OPENS), 'closes' => self::text($row, self::CLOSES)];
                }
            }

            return $rows;
        }
        foreach ($periods as $period) {
            $rows[] = ['dayOfWeek' => $period->dayOfWeek instanceof Weekday ? $period->dayOfWeek->value : $period->dayOfWeek, 'opens' => $period->opens, 'closes' => $period->closes];
        }

        return $rows;
    }

    /**
     * The periods to send, in the order of the form, each with the place on the form of the row it came
     * from; or a refusal for the page where a row names a day that is none of the seven. A row with
     * neither time typed is not sent.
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
            if ($opens === '' && $closes === '') {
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
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT, 'The frontend could not send a period whose day is none of the seven.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return ['periods' => $periods, 'rows' => $rows];
    }

    /**
     * The periods to send where the group of hours was drawn and sent, and what was typed is not what it was
     * drawn with: every row not left blank, whole, as {@see read()} gives them. A group drawn disabled sends
     * nothing, not even the hours it was drawn with, so it is never sent; the order of the rows is no change,
     * since the server keeps none.
     *
     * @param  Request  $request  The form.
     * @param  string  $drawnField  The form's field that carries the hours the group was drawn with, as {@see signature()} writes them.
     * @return array{periods: list<array{dayOfWeek: Weekday, opens: string, closes: string}>, rows: list<int>}|Refusal|null `invalidArgument`, on its row, for a day that is none of the seven; null where there is nothing to send.
     */
    public static function changed(Request $request, string $drawnField): array|Refusal|null
    {
        $drawn = $request->input($drawnField);
        if (! is_string($drawn)) {
            return null;
        }
        $sent = self::read($request);
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $typed = array_map(static fn (array $period): array => ['dayOfWeek' => $period['dayOfWeek']->value, 'opens' => $period['opens'], 'closes' => $period['closes']], $sent['periods']);

        return self::signature($typed) === $drawn ? null : $sent;
    }

    /**
     * Periods as the API answered them, as one text in no order, as a group of hours carries what it was
     * drawn with.
     *
     * @param  list<HoursPeriod>  $periods  The periods.
     */
    public static function drawn(array $periods): string
    {
        return self::signature(array_map(static fn (HoursPeriod $period): array => [
            'dayOfWeek' => $period->dayOfWeek instanceof Weekday ? $period->dayOfWeek->value : $period->dayOfWeek,
            'opens' => $period->opens,
            'closes' => $period->closes,
        ], $periods));
    }

    /**
     * Periods as one text, in no order.
     *
     * @param  list<array{dayOfWeek: string, opens: string, closes: string}>  $periods  The periods.
     */
    public static function signature(array $periods): string
    {
        $each = array_map(static fn (array $period): string => $period['dayOfWeek'].' '.$period['opens'].' '.$period['closes'], $periods);
        sort($each);

        return implode(';', $each);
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
            $error->checkIn, $error->linked, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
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
}
