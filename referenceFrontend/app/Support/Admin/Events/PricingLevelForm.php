<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\Omitted;
use App\ApiClient\PricingLevel;
use App\ApiClient\PricingLevelInput;
use App\ApiClient\PricingLevelInputMaterialsFee;
use App\ApiClient\PricingLevelInputMemberPrice;
use App\ApiClient\PricingLevelInputNonmemberPrice;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * The pricing levels of a course or a general event as their forms edit them (docs/design.md EVT-43,
 * EVT-5): a repeated group of rows (<x-repeater>, admin.shared.pricingLevelRow), each a level's name, a line
 * of description, its member's price, its nonmember's price, its materials fee and its number, and its id,
 * hidden, where it keeps a level the record has. The levels are sent whole (`pricingLevels`), as the course
 * and event operations take them: a row with an id keeps that level, one with none is new, and a level the
 * form drew and the person removed is left out, which retires it. A new row left empty is ignored. A price
 * is typed in whole units of the organization's currency and sent as minor units ({@see MoneyAmount}); an
 * empty one is none, never zero. The change form carries what it drew, as one text ({@see signatureOf()}),
 * so the levels are sent only where the rows were typed otherwise.
 *
 * Seats are limited in one of two ways, never both (EVT-43): one number for the record, or a number on each
 * level. The form's select Seat limit ({@see SEAT_LIMIT}) says which is in use, and only that one is sent:
 * {@see keptSeatLimit()} empties the other before the form is read.
 */
final readonly class PricingLevelForm
{
    /** The rows' field, named as the operations name the levels. */
    public const string FIELD = 'pricingLevels';

    /** The hidden field that says the form drew the rows, open to change, so a list left with no rows is sent empty. */
    public const string DRAWN = 'pricingLevelsDrawn';

    /** What the field of until when a person changes their option says under it, on a course's form and a general event's (EVT-44). */
    public const string CHANGE_HOURS_HINT = 'Where there are several options, a person can change theirs until this many hours before the first meeting. Empty: they can\'t change it themselves. An admin or the instructor can change it until attendance is submitted.';

    /** The field of whether a person's cancel after the time for changing the option keeps the materials fee, `1` or `0`, as the API names it (EVT-7). */
    public const string KEEPS_FEE = 'keepsMaterialsFee';

    /** What the field of keeping the materials fee says under it, on a course's form and a general event's (EVT-7). */
    public const string KEEPS_FEE_HINT = 'Yes: a person who cancels after the time for changing their option gets back what the cancellation terms give for the seat, and nothing of the materials fee, since the supplies are bought by then. Needs the hours above.';

    /** The select of how seats are limited, `none`, `whole` or `each` (EVT-43). */
    public const string SEAT_LIMIT = 'seatLimit';

    /** No limit: neither the record's number nor a level's is sent. */
    public const string NO_LIMIT = 'none';

    /** One number for the whole record, its field `seats`. */
    public const string WHOLE = 'whole';

    /** A number on each level, its rows' `limit`. */
    public const string EACH = 'each';

    /** What the select Seat limit says under it, the rule, which stands with script off too, when both are drawn. */
    public const string SEAT_LIMIT_HINT = 'Seats are limited by one number or by a number on each level, never both. Only the one chosen is saved.';

    /** A row's fields, as the operations name them. */
    public const array CELLS = ['id', 'name', 'description', 'memberPrice', 'nonmemberPrice', 'materialsFee', 'limit'];

    /** The prices of a row. */
    public const array PRICES = ['memberPrice', 'nonmemberPrice', 'materialsFee'];

    /** The values of an empty row. */
    public const array BLANK = ['id' => '', 'name' => '', 'description' => '', 'memberPrice' => '', 'nonmemberPrice' => '', 'materialsFee' => '', 'limit' => ''];

    /**
     * The rows a form draws of a record's levels offered: each as it would be typed.
     *
     * @param  ?list<PricingLevel>  $levels  The levels as the API answered them; null for a new record.
     * @return array<int, array<string, string>> By place.
     */
    public static function rowsOf(?array $levels): array
    {
        $rows = [];
        foreach ($levels ?? [] as $level) {
            if ($level->retired) {
                continue;
            }
            $rows[] = [
                'id' => $level->id,
                'name' => $level->name ?? '',
                'description' => $level->description ?? '',
                'memberPrice' => $level->memberPrice === null ? '' : MoneyAmount::typed($level->memberPrice->amount, $level->memberPrice->currency),
                'nonmemberPrice' => $level->nonmemberPrice === null ? '' : MoneyAmount::typed($level->nonmemberPrice->amount, $level->nonmemberPrice->currency),
                'materialsFee' => $level->materialsFee === null ? '' : MoneyAmount::typed($level->materialsFee->amount, $level->materialsFee->currency),
                'limit' => $level->limit === null ? '' : (string) $level->limit,
            ];
        }

        return $rows;
    }

    /**
     * The rows as they were typed and sent back after a refusal, by place; a field not by a place, as the
     * empty row's template names its fields, is no row.
     *
     * @param  array<array-key, mixed>|string|null  $typed  What old input holds under the rows' field.
     * @return array<int, array<string, string>>
     */
    public static function rowsTyped(mixed $typed): array
    {
        $rows = [];
        foreach (is_array($typed) ? $typed : [] as $place => $row) {
            if (! is_int($place)) {
                continue;
            }
            $row = is_array($row) ? $row : [];
            $rows[(int) $place] = array_map(static fn (string $cell): string => is_string($row[$cell] ?? null) ? $row[$cell] : '', array_combine(self::CELLS, self::CELLS));
        }

        return $rows;
    }

    /**
     * The one text a form carries of the rows it drew, which a change compares the rows sent with.
     *
     * @param  array<int, array<string, string>>  $rows  The rows, by place.
     */
    public static function signature(array $rows): string
    {
        $kept = [];
        foreach ($rows as $row) {
            if (self::isEmpty($row)) {
                continue;
            }
            $kept[] = array_map(static fn (string $cell): string => trim($row[$cell] ?? ''), array_combine(self::CELLS, self::CELLS));
        }

        return json_encode($kept, JSON_THROW_ON_ERROR);
    }

    /**
     * The signature of a record's levels as a form draws them.
     *
     * @param  ?list<PricingLevel>  $levels  The levels; null for none.
     */
    public static function signatureOf(?array $levels): string
    {
        return self::signature(self::rowsOf($levels));
    }

    /**
     * Whether the rows sent differ from those the form drew; true where it carries none drawn, and false
     * where the form did not send {@see DRAWN}, as from a form that drew no rows or drew them disabled. A
     * form that sends {@see DRAWN} with no row sends the list empty.
     *
     * @param  Request  $request  The form.
     * @param  ?string  $drawn  The signature the form carries; null for none.
     */
    public static function changed(Request $request, ?string $drawn): bool
    {
        if (! $request->request->has(self::DRAWN) && ! is_array($request->input(self::FIELD))) {
            return false;
        }

        return $drawn === null || $drawn !== self::signature(self::rowsTyped($request->input(self::FIELD)));
    }

    /**
     * Whether any row was typed in, so that a new record sends its levels.
     *
     * @param  Request  $request  The form.
     */
    public static function typed(Request $request): bool
    {
        foreach (self::rowsTyped($request->input(self::FIELD)) as $row) {
            if (! self::isEmpty($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The levels as sent, whole, or the faults of what cannot be sent, by field: an amount or a number that
     * cannot be read, and no level at all.
     *
     * @param  Request  $request  The form.
     * @param  string  $currency  The organization's currency; empty where it could not be read.
     * @param  bool  $nonmember  Whether a nonmember's price fits; false for an event for members, whose nonmember's price is not sent.
     * @param  array<string, string>  $faults  The fields at fault, which these join.
     * @return list<PricingLevelInput>
     */
    public static function read(Request $request, string $currency, bool $nonmember, array &$faults): array
    {
        $levels = [];
        $place = 0;
        foreach (self::rowsTyped($request->input(self::FIELD)) as $row) {
            if (self::isEmpty($row)) {
                continue;
            }
            $field = self::FIELD.'.'.$place;
            $amounts = [];
            foreach (self::PRICES as $price) {
                $typed = trim($row[$price]);
                $amounts[$price] = null;
                if ($typed === '' || ($price === 'nonmemberPrice' && ! $nonmember)) {
                    continue;
                }
                if ($currency === '') {
                    $faults["{$field}.{$price}"] = 'The organization\'s currency could not be read, so a price cannot be sent now. Try again in a moment.';

                    continue;
                }
                $amounts[$price] = MoneyAmount::minorUnits($typed, $currency);
                if ($amounts[$price] === null) {
                    $decimals = MoneyAmount::decimals($currency);
                    $faults["{$field}.{$price}"] = $decimals === 0 ? 'Enter a whole amount, or leave it empty.' : 'Enter an amount, with at most '.$decimals.' decimal places, or leave it empty.';
                }
            }
            $limit = trim($row['limit']);
            if ($limit !== '' && preg_match('/^[0-9]{1,6}$/', $limit) !== 1) {
                $faults["{$field}.limit"] = 'Enter a whole number, or leave it empty.';
            }
            $levels[] = new PricingLevelInput(
                $row['id'] === '' ? Omitted::Field : $row['id'],
                trim($row['name']) === '' ? Omitted::Field : trim($row['name']),
                trim($row['description']) === '' ? Omitted::Field : trim($row['description']),
                $limit === '' || ! ctype_digit($limit) ? Omitted::Field : (int) $limit,
                $amounts['memberPrice'] === null ? Omitted::Field : new PricingLevelInputMemberPrice($amounts['memberPrice'], $currency),
                $amounts['nonmemberPrice'] === null ? Omitted::Field : new PricingLevelInputNonmemberPrice($amounts['nonmemberPrice'], $currency),
                $amounts['materialsFee'] === null ? Omitted::Field : new PricingLevelInputMaterialsFee($amounts['materialsFee'], $currency),
            );
            $place++;
        }
        if ($levels === []) {
            $faults[self::FIELD] = 'Keep one pricing level at least.';
        }

        return $levels;
    }

    /**
     * The places of the rows that are read as levels, in the order they are sent: every row that is not
     * left empty ({@see read()}), so the level made from each is known by its place.
     *
     * @param  Request  $request  The form.
     * @return list<int>
     */
    public static function sentDestinations(Request $request): array
    {
        $places = [];
        foreach (self::rowsTyped($request->input(self::FIELD)) as $place => $row) {
            if (! self::isEmpty($row)) {
                $places[] = $place;
            }
        }

        return $places;
    }

    /**
     * How a record's seats are limited as its form first draws them: one number where the record has one,
     * a number on each level where any row has one, and no limit otherwise.
     *
     * @param  string  $seats  The record's number, as typed; empty for none.
     * @param  array<int, array<string, string>>  $rows  The rows drawn, by place.
     */
    public static function seatLimitOf(string $seats, array $rows): string
    {
        if (trim($seats) !== '') {
            return self::WHOLE;
        }
        foreach ($rows as $row) {
            if (trim($row['limit'] ?? '') !== '') {
                return self::EACH;
            }
        }

        return self::NO_LIMIT;
    }

    /**
     * Keep only the seat limit the form chose: empty the record's number unless one number was chosen, and
     * each row's number unless a number on each level was, so what is drawn hidden is never sent. A form
     * that sends no choice is read as it was typed.
     *
     * @param  Request  $request  The form.
     */
    public static function keptSeatLimit(Request $request): void
    {
        $chosen = FormInput::text($request, self::SEAT_LIMIT);
        if (! in_array($chosen, [self::NO_LIMIT, self::WHOLE, self::EACH], true)) {
            return;
        }
        $kept = [];
        if ($chosen !== self::WHOLE) {
            $kept['seats'] = '';
        }
        $rows = $request->input(self::FIELD);
        if ($chosen !== self::EACH && is_array($rows)) {
            foreach ($rows as $place => $row) {
                if (is_array($row) && array_key_exists('limit', $row)) {
                    $rows[$place]['limit'] = '';
                }
            }
            $kept[self::FIELD] = $rows;
        }
        $request->merge($kept);
    }

    /**
     * Whether a row holds nothing: no id and every field empty.
     *
     * @param  array<string, string>  $row  The row.
     */
    private static function isEmpty(array $row): bool
    {
        foreach (self::CELLS as $cell) {
            if (trim($row[$cell] ?? '') !== '') {
                return false;
            }
        }

        return true;
    }
}
