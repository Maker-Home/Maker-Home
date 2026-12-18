<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\Decode;
use App\Enums\ListFilterType;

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
     * The address's field of the saved view the person opened, by its id: a hint of which view is open,
     * which filters nothing and is never sent to the list's operation.
     */
    public const string VIEW = 'view';

    /** A yes-or-no filter's value as the list's report takes it, by the value the address holds. */
    private const array REPORT_YES_OR_NO = ['yes' => 'true', 'no' => 'false'];

    /**
     * @param  string  $routeName  The named route of the list's page, which takes the parameters {@see $routeParameters} names.
     * @param  string  $operation  The operation that answers the list, by its id in the contract.
     * @param  ?class-string<NeighborsRead>  $neighbors  The read of a record's neighbors; null where the list offers no stepping.
     * @param  ?string  $report  The key of the list's report, where it has one.
     * @param  ?ListFilter  $search  The search box's text filter; null where the list has none.
     * @param  list<ListFilter>  $filters  Its filters, in the order the bar draws them.
     * @param  list<ListOrder>  $orders  Its orders, in the order the Sort menu offers them.
     * @param  list<BuiltInView>  $views  Its built-in views, in the order the Views menu offers them.
     * @param  list<string>  $routeParameters  The parameters its route takes, the id of the record whose list it
     *                                         is (a discount code's claims, a certification's holders); none for
     *                                         most lists. Each names a filter of the list by the same field, set
     *                                         elsewhere, whose value the list's reader takes from the path alone
     *                                         ({@see ListReader::read()}): it goes to the operation, to the report
     *                                         and into a view saved on the record's page, which lists only the
     *                                         views of that record. A record's page that steps through such a
     *                                         list asks its read of neighbors with the record the path holds.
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
        public array $routeParameters = [],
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

    /**
     * The list's filters and search as its report takes them, by the same names, for a saved view
     * (docs/design.md REP-3): each field of the query but the order and the page, a yes or no as
     * the report writes it, and a day of a range taken as moments as the moment it begins in the
     * organization's time zone, in ISO 8601 with its offset; a range's preset as the preset, by its value;
     * and a choice that is the address's own as the field it sends, with what its value, or its default
     * where the address holds none, sends ({@see ListFilter::sentAs()}).
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, string>
     */
    public function reportParameters(ListQuery $query, \DateTimeZone $zone): array
    {
        $parameters = [];
        foreach ($query->withoutPage() as $field => $value) {
            $filter = $field === self::SORT ? null : $this->filterOf($field);
            if ($filter?->sentAs !== null) {
                continue;
            }
            $moment = $filter !== null && $filter->moments && $field !== $filter->preset ? $query->moment($field, $zone) : null;
            if ($filter !== null) {
                $parameters[$field] = match (true) {
                    $moment !== null => Decode::moment($moment),
                    $filter->type === ListFilterType::YesOrNo => self::REPORT_YES_OR_NO[$value] ?? $value,
                    default => $value,
                };
            }
        }
        foreach ($this->filters as $filter) {
            $sent = $filter->sentAs === null ? null : $filter->sent($query->get($filter->field));
            if ($sent !== null) {
                $parameters[(string) $filter->sentAs] = $sent;
            }
        }

        return $parameters;
    }

    /**
     * The address's query of a saved view of the list's report: its parameters by the list's own fields,
     * a yes or no as the address writes it, a moment of a range taken as moments as the day it falls on
     * in the organization's time zone, a field a choice of the address's own sends as the choice that sends
     * its value, or, where the view holds none, the choice that sends nothing, and its order. It is not read
     * yet: the list's reader keeps of it only what the list allows.
     *
     * @param  array<string, string>  $parameters  The view's parameters, by name.
     * @param  ?string  $sort  The view's order; null for the list's own.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, string>
     */
    public function viewQuery(array $parameters, ?string $sort, \DateTimeZone $zone): array
    {
        $query = [];
        foreach ($parameters as $name => $value) {
            $filter = $this->filterOf($name);
            if ($filter !== null && $filter->moments && $name !== $filter->preset) {
                $moment = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value);
                $query[$name] = $moment === false ? $value : $moment->setTimezone($zone)->format('Y-m-d');
            } elseif ($filter !== null) {
                $address = array_search($value, self::REPORT_YES_OR_NO, true);
                $query[$name] = $filter->type === ListFilterType::YesOrNo && is_string($address) ? $address : $value;
            }
        }
        foreach ($this->filters as $filter) {
            if ($filter->sentAs !== null) {
                $choice = array_search($parameters[$filter->sentAs] ?? null, $filter->sends, true);
                if (is_string($choice)) {
                    $query[$filter->field] = $choice;
                }
            }
        }
        if ($sort !== null) {
            $query[self::SORT] = $sort;
        }

        return $query;
    }
}
