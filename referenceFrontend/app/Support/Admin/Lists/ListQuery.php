<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\DatePreset;

/**
 * An admin list's query as its reader kept it from an address (docs/design.md ADM-1): each field the list
 * declares that the address set to a value the operation allows, as the address holds it, in the order the
 * list's address writes them. Everything about the list's state is here and nowhere else, so the address
 * made from it opens the same list for whoever follows it. Made only by {@see ListReader}.
 */
final readonly class ListQuery
{
    /**
     * @param  array<string, string>  $values  Each field kept, with its value, in the address's order.
     * @param  list<string>  $order  Every field the list reads, in the address's order.
     */
    public function __construct(
        public array $values,
        private array $order,
    ) {}

    /**
     * A field's value.
     *
     * @param  string  $field  The field.
     * @return ?string Null where it is not set.
     */
    public function get(string $field): ?string
    {
        return $this->values[$field] ?? null;
    }

    /**
     * A yes-or-no field as the operation takes it.
     *
     * @param  string  $field  The field.
     * @return ?bool Null where it is not set.
     */
    public function bool(string $field): ?bool
    {
        return match ($this->values[$field] ?? null) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }

    /**
     * A range's preset as the operation takes it ({@see ListFilter::withPreset()}).
     *
     * @param  string  $field  The field of the preset.
     * @return ?DatePreset Null where it is not set.
     */
    public function preset(string $field): ?DatePreset
    {
        return DatePreset::tryFrom($this->values[$field] ?? '');
    }

    /**
     * A day of a range of days as the moment it begins in a time zone, as an operation that takes the
     * range as moments is sent it ({@see ListFilter::asMoments()}).
     *
     * @param  string  $field  The field, which holds a day, `Y-m-d`.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?\DateTimeImmutable Null where it is not set.
     */
    public function moment(string $field, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $day = $this->values[$field] ?? null;
        $moment = $day === null ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);

        return $moment === false ? null : $moment;
    }

    /**
     * The query without the page: the filters, the search and the order. A view holds this, and the
     * neighbors are asked with it.
     *
     * @return array<string, string>
     */
    public function withoutPage(): array
    {
        return array_diff_key($this->values, [ListDeclaration::CURSOR => true]);
    }

    /**
     * The query with some fields set or dropped, at the list's first page.
     *
     * @param  array<string, ?string>  $changes  Each field to set, or to drop where null.
     * @return array<string, string> The query, in the address's order.
     */
    public function with(array $changes): array
    {
        $values = [...$this->withoutPage(), ...$changes];
        $query = [];
        foreach ($this->order as $field) {
            $value = $values[$field] ?? null;
            if ($value !== null && $value !== '') {
                $query[$field] = $value;
            }
        }

        return $query;
    }

    /**
     * Whether the query, the page left out, is exactly this one, as an open view is found.
     *
     * @param  array<string, string>  $query  The query of a view.
     */
    public function equals(array $query): bool
    {
        $mine = $this->withoutPage();
        ksort($mine);
        ksort($query);

        return $mine === $query;
    }

    /**
     * The same query without some fields.
     *
     * @param  list<string>  $fields  The fields to drop.
     */
    public function without(array $fields): self
    {
        return new self(array_diff_key($this->values, array_flip($fields)), $this->order);
    }
}
