<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\DatePreset;
use App\Enums\ListFilterType;

/**
 * The one reader of an admin list's address (docs/design.md ADM-1): it reads a query by the list's
 * declaration, keeps each field the list declares whose value the operation allows, and drops the rest,
 * so an address built from text nobody trusts asks the API only what the list itself would. A range of
 * days whose preset is kept keeps neither of its days, since the operation takes one or the other: so
 * a form sent with script off, which sends the preset and both day fields, asks the preset alone. The list's
 * page, its bar, its views and stepping from a record all read the address through it.
 */
final readonly class ListReader
{
    /** The pattern an id of the API keeps. */
    private const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /** The longest cursor the operations take. */
    private const int CURSOR_LENGTH = 512;

    /**
     * The list's query as the address holds it.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  array<array-key, mixed>  $query  The address's query, as the request or a parsed address gives it.
     */
    public static function read(ListDeclaration $list, array $query): ListQuery
    {
        $text = static fn (string $field): ?string => isset($query[$field]) && is_string($query[$field]) && $query[$field] !== '' ? $query[$field] : null;
        $kept = [];
        foreach ($list->fields() as $field) {
            $value = $text($field);
            if ($value !== null && self::allows($list, $field, $value)) {
                $kept[$field] = $value;
            }
        }

        foreach ($list->filters as $filter) {
            if ($filter->preset !== null && isset($kept[$filter->preset])) {
                unset($kept[$filter->field], $kept[(string) $filter->until]);
            }
        }

        return new ListQuery($kept, $list->fields());
    }

    /**
     * Whether the operation allows this value of one of the list's fields.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  string  $field  The field.
     * @param  string  $value  Its value in the address, not empty.
     */
    private static function allows(ListDeclaration $list, string $field, string $value): bool
    {
        if ($field === ListDeclaration::SORT) {
            return $list->order($value) !== null;
        }
        if ($field === ListDeclaration::CURSOR) {
            return strlen($value) <= self::CURSOR_LENGTH;
        }
        $filter = $list->filterOf($field);

        return match ($filter?->type) {
            ListFilterType::Choice, ListFilterType::YesOrNo => array_key_exists($value, $filter->choices),
            ListFilterType::Record => preg_match(self::ID, $value) === 1,
            ListFilterType::Days => $field === $filter->preset ? DatePreset::tryFrom($value) !== null : self::isDay($value),
            ListFilterType::Text => mb_strlen($value) <= ListFilter::TEXT_LENGTH,
            null => false,
        };
    }

    /**
     * Whether a value is a day, `Y-m-d`, as a date field sends it.
     *
     * @param  string  $value  The value.
     */
    private static function isDay(string $value): bool
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $read !== false && $read->format('Y-m-d') === $value;
    }
}
