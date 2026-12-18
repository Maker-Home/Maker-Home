<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\Enums\ListFilterType;
use App\Support\Ids;

/**
 * The one reader of an admin list's address (docs/design.md ADM-1): it reads a query by the list's
 * declaration, keeps each field the list declares whose value the operation allows, and drops the rest,
 * so an address built from text nobody trusts asks the API only what the list itself would. A range of
 * days whose preset is kept keeps neither of its days, since the operation takes one or the other: so
 * a form sent with script off, which sends the preset and both day fields, asks the preset alone. With
 * script off a range's panel also sends its mode as Last, with its number and unit, or as Quarter, with the
 * quarter, in fields of its own that never reach the API ({@see BarRange}): the reader makes the one preset
 * from the first, and the quarter's own days from the second. A filter
 * offered only beside another ({@see ListFilter::onlyWith()}) is dropped where that other is not kept, and a choice's
 * default ({@see ListFilter::byDefault()}) is dropped, since the list holds it while the address sets none. The list's
 * page, its bar, its views and stepping from a record all read the address through it.
 */
final readonly class ListReader
{
    /** The pattern an id of the API keeps. */
    private const string ID = Ids::REGEX;

    /** The longest cursor the operations take. */
    private const int CURSOR_LENGTH = 512;

    /**
     * The list's query as the address holds it. A field a parameter of the list's route names, the record
     * whose list it is, is taken from the path alone: a value of it in the query is dropped.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  array<array-key, mixed>  $query  The address's query, as the request or a parsed address gives it.
     * @param  array<string, string>  $routeParameters  The values of the parameters of the list's route, as its path holds them; none for most lists.
     */
    public static function read(ListDeclaration $list, array $query, array $routeParameters = []): ListQuery
    {
        foreach ($list->filters as $filter) {
            if ($filter->preset !== null) {
                $query = self::modeOf($filter, $query);
            }
        }
        $fixed = array_flip($list->routeParameters);
        $text = static fn (string $field): ?string => match (true) {
            isset($fixed[$field]) => isset($routeParameters[$field]) && $routeParameters[$field] !== '' ? $routeParameters[$field] : null,
            isset($query[$field]) && is_string($query[$field]) && $query[$field] !== '' => $query[$field],
            default => null,
        };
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
            if ($filter->onlyWith !== null && ! isset($kept[$filter->onlyWith])) {
                unset($kept[$filter->field]);
            }
        }

        return new ListQuery($kept, $list->fields());
    }

    /**
     * A query whose range's panel sent a mode with fields of its own, made into what the operation takes:
     * Last with its number and unit into the one preset, `last14Days`; Quarter into the quarter's first and
     * last day, as the range's day fields send them. A mode whose fields name nothing is dropped.
     *
     * @param  ListFilter  $filter  The range of days, which takes a preset.
     * @param  array<array-key, mixed>  $query  The address's query.
     * @return array<array-key, mixed>
     */
    private static function modeOf(ListFilter $filter, array $query): array
    {
        $preset = (string) $filter->preset;
        $own = static fn (string $suffix): string => is_string($query[$preset.$suffix] ?? null) ? $query[$preset.$suffix] : '';
        $mode = $query[$preset] ?? null;
        if ($mode === BarRange::LAST) {
            $query[$preset] = DatePreset::count($own(BarRange::COUNT), $own(BarRange::UNIT))?->value;
        }
        if ($mode === BarRange::QUARTER) {
            unset($query[$preset]);
            $start = preg_match('/^([0-9]{4})Q([1-4])$/', $own(BarRange::QUARTER_FIELD), $quarter) === 1
                ? new \DateTimeImmutable(sprintf('%s-%02d-01', $quarter[1], ((int) $quarter[2] - 1) * 3 + 1))
                : null;
            if ($start !== null) {
                $query[$filter->field] = $start->format('Y-m-d');
                $query[(string) $filter->until] = $start->modify($filter->lastDayIncluded ? '+3 months -1 day' : '+3 months')->format('Y-m-d');
            }
        }

        return $query;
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
            ListFilterType::Choice, ListFilterType::YesOrNo => array_key_exists($value, $filter->choices) && $value !== $filter->default,
            ListFilterType::Record => preg_match(self::ID, $value) === 1,
            ListFilterType::Person => preg_match(self::ID, $value) === 1 || array_key_exists($value, $filter->choices),
            ListFilterType::Days => $field === $filter->preset ? DatePreset::tryParse($value) !== null : self::isDay($value),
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
