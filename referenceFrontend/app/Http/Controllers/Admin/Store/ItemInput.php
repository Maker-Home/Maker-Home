<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ChangeItemRequest;
use App\ApiClient\ChangeItemRequestIncludedUnits;
use App\ApiClient\ChangeItemRequestPrices;
use App\ApiClient\CreateItemRequest;
use App\ApiClient\CreateItemRequestIncludedUnits;
use App\ApiClient\CreateItemRequestPrices;
use App\ApiClient\IncludedUnitType;
use App\ApiClient\Item;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Support\Admin\IncludedWords;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * An item form's fields as the item operations take them (createItem, changeItem): its name and
 * description, who can buy it, its prices, each a row of a term and an amount typed in whole units of the
 * organization's currency and sent as the count of minor units the API takes ({@see MoneyAmount}), or
 * "Any amount" where the giver chooses, a row left empty being ignored, its grace typed in days
 * and sent in seconds, whether it is offered and whether the Store shows it; a new one also whether it is a donation and whether it has
 * numbered units, which never change. A price or a number that is not one, a price both typed and left to
 * the giver, no price at all, or a choice not in the contract's list cannot be sent, so it is answered here
 * as the API answers a malformed field, on that field; everything else is the API's to judge. A change sends
 * every field, its prices whole, since a price left out is taken off. An item with numbered units also sends
 * the units its plans, roles and certifications include without charge (SVC-11), the rows whole, where the
 * form drew them ({@see self::INCLUDED_DRAWN}): each row with its type, the record of that type in its own
 * field (`planId`, `roleId`, `certificationId`) and a whole number of units from 1, a row removed from the
 * form or left empty being left out.
 */
final readonly class ItemInput
{
    /** Seconds in a day: the grace is typed in days. */
    public const int DAY = 86400;

    /** The most days the holder of a unit may be given to clear it, as the operations allow (SVC-15). */
    public const int MOST_CLEAR_DAYS = 365;

    /** The most days a grace may be typed as: a year, as the operations allow. */
    public const int MOST_DAYS = 365;

    /** The rows of the prices, each by its place: `prices[0][term]`. */
    public const string PRICES = 'prices';

    /** The field of whether the Store shows the item. */
    public const string SHOWN_IN_STORE = 'shownInStore';

    /** A row's term. */
    public const string TERM = 'term';

    /** A row's amount. */
    public const string AMOUNT = 'amount';

    /** A row's box where the giver chooses the amount. */
    public const string ANY_AMOUNT = 'anyAmount';

    /** The rows of the units included without charge, each by its place: `includedUnits[0][planId]`. */
    public const string INCLUDED = 'includedUnits';

    /** The field that says the form drew the rows of included units, so that they are sent whole. */
    public const string INCLUDED_DRAWN = 'includedUnitsDrawn';

    /** A row's type: what its units are included with. */
    public const string TYPE = 'type';

    /** A plan's row's plan. */
    public const string PLAN_ID = 'planId';

    /** A role's row's role. */
    public const string ROLE_ID = 'roleId';

    /** A certification's row's certification. */
    public const string CERTIFICATION_ID = 'certificationId';

    /** A row's number of units. */
    public const string UNITS = 'units';

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what you entered is not right.';

    /**
     * @param  Request  $request  The form's request.
     * @param  string  $currency  The organization's currency, which every amount is in.
     */
    public function __construct(private Request $request, private string $currency) {}

    /**
     * The item to make.
     *
     * @return CreateItemRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toCreate(): CreateItemRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        $prices = array_map(static fn (array $price): CreateItemRequestPrices => new CreateItemRequestPrices($price['term'], $price['amount']), $read['prices']);
        $numbered = $this->request->input('numbered') === '1';
        $included = $numbered && $read['included'] !== null
            ? array_map(static fn (array $row): CreateItemRequestIncludedUnits => new CreateItemRequestIncludedUnits($row['type'], $row['units'], ...$row['record']), $read['included'])
            : Omitted::Field;

        return new CreateItemRequest($read['name'], $prices, $numbered, $read['takenBy'], $read['gracePeriodSeconds'],
            description: $read['description'], donation: $this->request->input('donation') === '1', clearDays: $read['clearDays'], offered: $read['offered'], shownInStore: $read['shownInStore'], includedUnits: $included);
    }

    /**
     * The item's fields as they now stand.
     *
     * @return ChangeItemRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toChange(): ChangeItemRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        $prices = array_map(static fn (array $price): ChangeItemRequestPrices => new ChangeItemRequestPrices($price['term'], $price['amount']), $read['prices']);
        $included = $read['included'] === null ? Omitted::Field
            : array_map(static fn (array $row): ChangeItemRequestIncludedUnits => new ChangeItemRequestIncludedUnits($row['type'], $row['units'], ...$row['record']), $read['included']);

        return new ChangeItemRequest(name: $read['name'], description: $read['description'], prices: $prices, takenBy: $read['takenBy'],
            gracePeriodSeconds: $read['gracePeriodSeconds'], clearDays: $read['clearDays'], offered: $read['offered'], shownInStore: $read['shownInStore'], includedUnits: $included);
    }

    /**
     * Every field but whether it is a donation and whether it has numbered units.
     *
     * @return array{name: string, description: ?string, prices: list<array{term: ItemPriceTerm, amount: ?int}>, takenBy: ItemTakenBy, gracePeriodSeconds: int, clearDays: int|Omitted, offered: bool, shownInStore: bool, included: ?list<array{type: IncludedUnitType, units: int, record: array<string, string>}>}|Refusal
     */
    private function read(): array|Refusal
    {
        $faults = [];
        $prices = [];
        $rows = $this->request->input(self::PRICES);
        foreach (is_array($rows) ? $rows : [] as $place => $row) {
            $row = is_array($row) ? $row : [];
            $field = self::PRICES.'.'.$place.'.'.self::AMOUNT;
            $typed = is_string($row[self::AMOUNT] ?? null) ? trim($row[self::AMOUNT]) : '';
            $any = ($row[self::ANY_AMOUNT] ?? null) === '1';
            if ($typed === '' && ! $any) {
                continue;
            }
            $term = is_string($row[self::TERM] ?? null) ? ItemPriceTerm::tryFrom($row[self::TERM]) : null;
            if ($term === null) {
                $faults[self::PRICES.'.'.$place.'.'.self::TERM] = 'Choose a term.';

                continue;
            }
            if ($typed !== '' && $any) {
                $faults[$field] = 'Enter an amount or choose Any amount, not both.';

                continue;
            }
            $amount = $any ? null : MoneyAmount::minorUnits($typed, $this->currency);
            if (! $any && $amount === null) {
                $decimals = MoneyAmount::decimals($this->currency);
                $faults[$field] = $decimals === 0 ? 'Enter a whole amount.' : 'Enter an amount, with at most '.$decimals.' decimal places.';

                continue;
            }
            $prices[] = ['term' => $term, 'amount' => $amount];
        }
        $included = $this->request->has(self::INCLUDED_DRAWN) ? $this->included($faults) : null;
        if ($prices === [] && $faults === []) {
            $faults['prices'] = 'Give at least one price.';
        }
        $days = filter_var(trim($this->text('gracePeriodDays')), FILTER_VALIDATE_INT);
        if ($days === false || $days < 0 || $days > self::MOST_DAYS) {
            $faults['gracePeriodSeconds'] = 'Enter a whole number of days, up to '.self::MOST_DAYS.'.';
        }
        // Where the form sends no days, none are sent: the item keeps its own, or a new one takes the server's default.
        $clearDays = $this->request->has('clearDays') ? filter_var(trim($this->text('clearDays')), FILTER_VALIDATE_INT) : Omitted::Field;
        if ($clearDays === false || (is_int($clearDays) && ($clearDays < 0 || $clearDays > self::MOST_CLEAR_DAYS))) {
            $faults['clearDays'] = 'Enter a whole number of days, up to '.self::MOST_CLEAR_DAYS.'.';
        }
        $takenBy = ItemTakenBy::tryFrom($this->text('takenBy'));
        if ($takenBy === null) {
            $faults['takenBy'] = 'Choose who can buy it.';
        }
        if ($faults !== [] || $takenBy === null || $days === false || $clearDays === false) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT, 'The frontend could not send a field: a price or a number it cannot read, no price, or a choice not in the list.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }
        $description = trim($this->text('description'));

        return [
            'name' => $this->text('name'),
            'description' => $description === '' ? null : $description,
            'prices' => $prices,
            'takenBy' => $takenBy,
            'gracePeriodSeconds' => $days * self::DAY,
            'clearDays' => $clearDays,
            'offered' => $this->request->boolean('offered'),
            'shownInStore' => $this->request->boolean(self::SHOWN_IN_STORE),
            'included' => $included,
        ];
    }

    /**
     * The rows of included units the form sent, in order, with a fault for each it cannot send.
     *
     * @param  array<string, string>  $faults  The faults so far, added to.
     * @return list<array{type: IncludedUnitType, units: int, record: array<string, string>}> Each row's type, units and the field that names its record.
     */
    private function included(array &$faults): array
    {
        $included = [];
        $rows = $this->request->input(self::INCLUDED);
        foreach (is_array($rows) ? $rows : [] as $place => $row) {
            $row = is_array($row) ? $row : [];
            $type = is_string($row[self::TYPE] ?? null) ? IncludedUnitType::tryFrom($row[self::TYPE]) : null;
            if ($type === null) {
                continue;
            }
            $field = self::idField($type->value);
            $record = is_string($row[$field] ?? null) ? trim($row[$field]) : '';
            $typed = is_string($row[self::UNITS] ?? null) ? trim($row[self::UNITS]) : '';
            if ($record === '' && $typed === '') {
                continue;
            }
            if ($record === '') {
                $faults[self::INCLUDED.'.'.$place.'.'.$field] = 'Choose a '.strtolower(IncludedWords::typeLabel($type)).' for each row with units.';

                continue;
            }
            $units = filter_var($typed, FILTER_VALIDATE_INT);
            if ($units === false || $units < 1) {
                $faults[self::INCLUDED.'.'.$place.'.'.self::UNITS] = 'Enter a whole number of units, 1 or more.';

                continue;
            }
            $included[] = ['type' => $type, 'units' => $units, 'record' => [$field => $record]];
        }

        return $included;
    }

    /**
     * The field of a row that names its record, by the row's type: `planId`, `roleId`, `certificationId`.
     *
     * @param  string  $type  The row's type, as the API writes it.
     */
    public static function idField(string $type): string
    {
        return match (IncludedUnitType::tryFrom($type)) {
            IncludedUnitType::Role => self::ROLE_ID,
            IncludedUnitType::Certification => self::CERTIFICATION_ID,
            default => self::PLAN_ID,
        };
    }

    /**
     * The rows of included units the form draws (<x-repeater>), each by its place: after a refusal or a
     * press of Add or Remove, the rows as they were sent, an empty one among them; otherwise the item's own
     * rows. A row's name is read from the item's answer, by its type and its record's id; a row of a type
     * this client does not know is left out, since it cannot be sent. Where there are none, the list draws
     * one empty row ({@see self::includedBlank()}).
     *
     * @param  ?Item  $item  The item edited; null for a new one.
     * @param  ?array<array-key, mixed>  $old  The rows as they were sent, as the session kept them; null where nothing was.
     * @param  bool  $typed  Whether the form is drawn again with what was sent.
     * @return array<int, array{type: string, id: string, units: string, name: ?string}>
     */
    public static function includedRows(?Item $item, ?array $old, bool $typed): array
    {
        $names = [];
        $rows = [];
        foreach ($item->includedUnits ?? [] as $row) {
            if (! $row->type instanceof IncludedUnitType) {
                continue;
            }
            $record = match ($row->type) {
                IncludedUnitType::Plan => $row->plan,
                IncludedUnitType::Role => $row->role,
                IncludedUnitType::Certification => $row->certification,
            };
            if ($record === null) {
                continue;
            }
            $names[$row->type->value.' '.$record->id] = $record->name;
            $rows[] = ['type' => $row->type->value, 'id' => $record->id, 'units' => (string) $row->units, 'name' => $record->name];
        }
        if (! $typed || $old === null) {
            return $rows;
        }
        $rows = [];
        foreach ($old as $place => $row) {
            $row = is_array($row) ? $row : [];
            $sentType = $row[self::TYPE] ?? null;
            $type = is_string($sentType) ? IncludedUnitType::tryFrom($sentType) : null;
            if ($sentType !== null && $type === null) {
                continue;
            }
            $id = $type === null ? '' : ($row[self::idField($type->value)] ?? '');
            $id = is_string($id) ? $id : '';
            $units = is_string($row[self::UNITS] ?? null) ? $row[self::UNITS] : '';
            $type ??= IncludedUnitType::Plan;
            $rows[(int) $place] = ['type' => $type->value, 'id' => $id, 'units' => $units, 'name' => $names[$type->value.' '.$id] ?? null];
        }

        return $rows;
    }

    /**
     * The values of an empty row of included units: the first type the person may list, or a plan.
     *
     * @param  list<IncludedUnitType>  $listable  The types whose records the person may list.
     * @return array{type: string, id: string, units: string, name: null}
     */
    public static function includedBlank(array $listable): array
    {
        return ['type' => ($listable[0] ?? IncludedUnitType::Plan)->value, 'id' => '', 'units' => '', 'name' => null];
    }

    /**
     * A text field as it was typed.
     *
     * @param  string  $field  The field, in dot notation.
     * @return string Empty when it was not sent or is not text.
     */
    private function text(string $field): string
    {
        $value = $this->request->input($field);

        return is_string($value) ? $value : '';
    }
}
