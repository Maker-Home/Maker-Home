<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * What an admin list declares about itself, once, where its screen registers it
 * in its own service provider (docs/design.md ADM-1): its route, its operation, the read of a record's
 * neighbors and the report where it has them; the search box; its filters, in the order the bar draws
 * them; its orders, each a value of the operation's `sort`; and its built-in views. The list's reader
 * ({@see ListReader}), its bar ({@see ListBars}) and stepping from a record ({@see Stepping}) all read it,
 * and nothing of it is built for one list alone.
 */
final readonly class ListDeclaration
{
    /** The address's field of the order, as every list's operation names it. */
    public const string SORT = 'sort';

    /** The address's field of the page, the operation's cursor. */
    public const string CURSOR = 'cursor';

    /**
     * @param  string  $routeName  The named route of the list's page, which takes no parameters.
     * @param  string  $operation  The operation that answers the list, by its id in the contract.
     * @param  ?class-string<NeighborsRead>  $neighbors  The read of a record's neighbors; null where the list offers no stepping.
     * @param  ?string  $report  The key of the list's report, where it has one.
     * @param  ?ListFilter  $search  The search box's text filter; null where the list has none.
     * @param  list<ListFilter>  $filters  Its filters, in the order the bar draws them.
     * @param  list<ListOrder>  $orders  Its orders, in the order the Sort menu offers them.
     * @param  list<BuiltInView>  $views  Its built-in views, in the order the Views menu offers them.
     */
    public function __construct(
        public string $routeName,
        public string $operation,
        public ?string $neighbors = null,
        public ?string $report = null,
        public ?ListFilter $search = null,
        public array $filters = [],
        public array $orders = [],
        public array $views = [],
    ) {}

    /**
     * Every field of the address the list reads, in the order its address writes them: the search, each
     * filter's, the order, and the page.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        $fields = $this->search === null ? [] : [$this->search->field];
        foreach ($this->filters as $filter) {
            array_push($fields, ...$filter->fields());
        }
        if ($this->orders !== []) {
            $fields[] = self::SORT;
        }
        $fields[] = self::CURSOR;

        return $fields;
    }

    /**
     * The filters' fields, those of a range of days both, without the search, the order or the page.
     *
     * @return list<string>
     */
    public function filterFields(): array
    {
        $fields = [];
        foreach ($this->filters as $filter) {
            array_push($fields, ...$filter->fields());
        }

        return $fields;
    }

    /**
     * The order of a value of `sort`.
     *
     * @param  string  $value  The value.
     * @return ?ListOrder Null where the list declares none so.
     */
    public function order(string $value): ?ListOrder
    {
        foreach ($this->orders as $order) {
            if ($order->value === $value) {
                return $order;
            }
        }

        return null;
    }

    /**
     * The filter that reads a field of the address, the search's included.
     *
     * @param  string  $field  The field.
     * @return ?ListFilter Null where no filter reads it.
     */
    public function filterOf(string $field): ?ListFilter
    {
        foreach ([...($this->search === null ? [] : [$this->search]), ...$this->filters] as $filter) {
            if (in_array($field, $filter->fields(), true)) {
                return $filter;
            }
        }

        return null;
    }
}
