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
 * level. Each row's Seats cell is a switch No limit ({@see LEVEL_NO_LIMIT}) with the level's number beside
 * it, and with several rows a last row holds the same for the record's number (`seats`, its switch
 * {@see SEATS_NO_LIMIT}). With one row, its number is the record's. {@see keptSeatLimit()} reads the
 * switches before the form is read: a number whose switch says No limit is emptied, and the one row's
 * number is sent as the record's.
 */
final readonly class PricingLevelForm
{
    /** The rows' field, named as the operations name the levels. */
    public const string FIELD = 'pricingLevels';

    /** The hidden field that says the form drew the rows, open to change, so a list left with no rows is sent empty. */
    public const string DRAWN = 'pricingLevelsDrawn';

    /** The field of whether a person's cancel after the full-refund deadline keeps the materials fee, `1` or `0`, as the API names it (EVT-7); the tick Refund materials fee sends it the other way round. */
    public const string KEEPS_FEE = 'keepsMaterialsFee';

    /** What the tick Refund materials fee says under it, on a course's form and a general event's (EVT-7). */
    public const string KEEPS_FEE_HINT = 'Unticked, the materials fee is kept whole on a cancel after this deadline, since the supplies are bought by then.';

    /** The record's own number of seats, as the operations name it. */
    public const string SEATS = 'seats';

    /** The switch No limit of the record's number, `1` on and `0` off; the form that draws it sends it always. */
    public const string SEATS_NO_LIMIT = 'seatsNoLimit';

    /** The switch No limit of a row's number, a field of the row, `1` on and `0` off; never sent to the API. */
    public const string LEVEL_NO_LIMIT = 'noLimit';

    /** What the hint under the levels says of seats. */
    public const string SEATS_HINT = 'Seats are the people who attend, never the instructor.';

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
     * The rows a form draws with the record's number of seats: with one row, its Seats cell is the
     * record's number, so the row takes it where the record has one; with several, each row keeps its own.
     *
     * @param  array<int, array<string, string>>  $rows  The rows drawn, by place.
     * @param  string  $seats  The record's number, as typed; empty for none.
     * @return array<int, array<string, string>>
     */
    public static function withRecordSeats(array $rows, string $seats): array
    {
        if (count($rows) === 1 && trim($seats) !== '') {
            $place = array_key_first($rows);
            $rows[$place]['limit'] = trim($seats);
        }

        return $rows;
    }

    /**
     * What the total row says while the levels hold the numbers: each level's number, or no limit, joined
     * ("6 and no limit", "6, 2 and 4", "No limit and 6").
     *
     * @param  list<?int>  $limits  Each level's number, in order; null for none.
     */
    public static function totalWords(array $limits): string
    {
        $words = array_map(static fn (?int $limit): string => $limit === null ? 'no limit' : (string) $limit, $limits);
        $last = array_pop($words);

        return ucfirst($words === [] ? (string) $last : implode(', ', $words).' and '.$last);
    }

    /**
     * Read the seat switches before the form is read (EVT-43): empty the record's number where its switch
     * says No limit, and each row's where its own does; with one row, send its number as the record's and
     * none on the row, since its Seats cell is the record's number. A form that draws no switches, as one
     * that sends no {@see SEATS_NO_LIMIT}, is read as it was typed. A row's switch stays in what was typed,
     * so a form drawn again after a refusal draws it as it was.
     *
     * @param  Request  $request  The form.
     */
    public static function keptSeatLimit(Request $request): void
    {
        if (! $request->request->has(self::SEATS_NO_LIMIT)) {
            return;
        }
        $kept = [self::SEATS => FormInput::text($request, self::SEATS_NO_LIMIT) === '1' ? '' : FormInput::text($request, self::SEATS)];
        $rows = $request->input(self::FIELD);
        if (is_array($rows)) {
            $places = [];
            foreach ($rows as $place => $row) {
                if (! is_int($place) || ! is_array($row)) {
                    continue;
                }
                if (($row[self::LEVEL_NO_LIMIT] ?? null) === '1') {
                    $rows[$place]['limit'] = '';
                }
                $places[] = $place;
            }
            if (count($places) === 1) {
                $limit = $rows[$places[0]]['limit'] ?? '';
                $kept[self::SEATS] = is_string($limit) ? $limit : '';
                unset($rows[$places[0]]['limit']);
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
