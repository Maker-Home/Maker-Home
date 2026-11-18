<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\PermissionKey;
use App\Enums\ListFilterType;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Makes the bar over an admin list ({@see ListBar}) from the list's declaration and its query as its
 * reader kept it (docs/design.md ADM-1, SEC-10). A filter, an order or a built-in view on a field the person
 * is not shown, by the permissions the contract names for it, is left out; the API still refuses it. The
 * open view is the built-in view whose query equals the address's, the page left out, and is never
 * stored. The choices of a record are read only where its pill is drawn.
 */
final readonly class ListBars
{
    /** What Views says while no view is open. */
    public const string VIEWS = 'Views';

    /** What Sort says while the list is in its default order. */
    public const string SORT = 'Sort';

    /** The first choice of a menu, which clears the filter. */
    public const string ANY = 'Any';

    /** What a control of a list says where the person lacks the permission for it, drawn disabled. */
    public const string NO_PERMISSION = 'You do not have permission for this.';

    /**
     * @param  CurrentPerson  $access  What the person is shown.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  Container  $container  Makes the readers of a record's choices.
     */
    public function __construct(
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Container $container,
    ) {}

    /**
     * The bar over the list as its address stands.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     */
    public function bar(ListDeclaration $list, ListQuery $query): ListBar
    {
        $address = fn (array $changes): string => $this->urls->route($list->routeName, $query->with($changes));
        $pills = [];
        $more = [];
        $set = 0;
        foreach ($list->filters as $filter) {
            if (! $this->shown($filter->shownWith)) {
                continue;
            }
            $pill = $this->pill($filter, $query, $address);
            $set += $pill->set ? 1 : 0;
            if ($filter->shown || $pill->set) {
                $pills[] = $pill;
            } else {
                $more[] = $pill;
            }
        }
        $views = [];
        $open = null;
        foreach ($list->views as $view) {
            if ($this->viewShown($list, $view)) {
                $current = $query->equals($view->query);
                $open = $current ? $view->name : $open;
                $views[] = new BarLink($view->name, $this->urls->route($list->routeName, $view->query), $current);
            }
        }
        $orders = [];
        $sortButton = self::SORT;
        $shownOrders = array_values(array_filter($list->orders, fn (ListOrder $order): bool => $this->shown($order->shownWith)));
        if ($shownOrders !== []) {
            $orders[] = new BarLink('Default', $address([ListDeclaration::SORT => null]), $query->get(ListDeclaration::SORT) === null);
            foreach ($shownOrders as $order) {
                $current = $query->get(ListDeclaration::SORT) === $order->value;
                $sortButton = $current ? self::SORT.': '.$order->label : $sortButton;
                $orders[] = new BarLink($order->label, $address([ListDeclaration::SORT => $order->value]), $current);
            }
        }
        $search = $list->search !== null && $this->shown($list->search->shownWith) ? $list->search : null;
        $kept = $query->withoutPage();
        $from = $this->urls->route($list->routeName, $query->values, false);

        return new ListBar(
            $this->urls->route($list->routeName),
            $search === null ? null : new BarField($search->field, $search->label, $query->get($search->field) ?? '', 'search'),
            $search === null ? $kept : array_diff_key($kept, [$search->field => true]),
            $open === null ? self::VIEWS : 'View: '.$open,
            $views,
            $sortButton,
            $orders,
            $pills,
            $more,
            $set,
            $set > 0 ? $address(array_fill_keys($list->filterFields(), null)) : null,
            strlen($from) <= ListAddress::LENGTH ? [ListAddress::FIELD => $from] : [],
        );
    }

    /**
     * One filter's pill.
     *
     * @param  ListFilter  $filter  The filter.
     * @param  ListQuery  $query  The list's query.
     * @param  \Closure(array<string, ?string>): string  $address  The list's address with some fields changed.
     */
    private function pill(ListFilter $filter, ListQuery $query, \Closure $address): BarPill
    {
        $values = array_map($query->get(...), $filter->fields());
        $set = array_filter($values, static fn (?string $value): bool => $value !== null) !== [];
        $cleared = array_fill_keys($filter->fields(), null);
        if (! $filter->type->isMenu()) {
            $fields = $filter->type === ListFilterType::Days
                ? [new BarField($filter->field, 'From', $values[0] ?? '', 'date'), new BarField((string) $filter->until, 'Before', $values[1] ?? '', 'date')]
                : [new BarField($filter->field, $filter->label, $values[0] ?? '', 'text')];
            $shownValue = $filter->type === ListFilterType::Days ? self::days($values[0] ?? null, $values[1] ?? null) : (string) ($values[0] ?? '');

            return new BarPill($filter->field, $filter->label, $set ? $filter->label.': '.$shownValue : $filter->label, $set,
                [], $fields, array_diff_key($query->withoutPage(), $cleared), $set ? $address($cleared) : null);
        }
        $choices = $filter->type === ListFilterType::Record ? $this->records($filter) : $filter->choices;
        $value = $values[0] ?? null;
        $links = [new BarLink(self::ANY, $address($cleared), $value === null)];
        foreach ($choices as $choice => $label) {
            $links[] = new BarLink($label, $address([$filter->field => (string) $choice]), $value === (string) $choice);
        }
        $chosen = $value === null ? null : ($choices[$value] ?? null);

        return new BarPill($filter->field, $filter->label, $chosen === null ? $filter->label : $filter->label.': '.$chosen, $set, $links, [], [], null);
    }

    /**
     * The choices of a record's filter, as its reader reads them for the person.
     *
     * @param  ListFilter  $filter  The filter, of a record.
     * @return array<string, string> Each record's name by its id; none where they cannot be read.
     */
    private function records(ListFilter $filter): array
    {
        if ($filter->records === null) {
            return [];
        }
        $reader = $this->container->make($filter->records);

        return $reader instanceof RecordChoices ? ($reader->choices() ?? []) : [];
    }

    /**
     * Whether a built-in view is shown: each field it sets is a filter or an order the person is shown.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  BuiltInView  $view  The view.
     */
    private function viewShown(ListDeclaration $list, BuiltInView $view): bool
    {
        foreach ($view->query as $field => $value) {
            $shownWith = $field === ListDeclaration::SORT ? $list->order($value)?->shownWith : $list->filterOf($field)?->shownWith;
            if ($shownWith === null || ! $this->shown($shownWith)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the person is shown a field: it asks no permission beyond the list's, or they hold one of those it asks.
     *
     * @param  list<PermissionKey>  $shownWith  The permissions that show it.
     */
    private function shown(array $shownWith): bool
    {
        foreach ($shownWith as $permission) {
            if ($this->access->holds($permission)) {
                return true;
            }
        }

        return $shownWith === [];
    }

    /**
     * A range of days as its pill says it: "from 3 Jan 2026", "before 9 Jan 2026", or both.
     *
     * @param  ?string  $from  The first day, `Y-m-d`.
     * @param  ?string  $before  The day it ends before, `Y-m-d`.
     */
    private static function days(?string $from, ?string $before): string
    {
        $day = static function (string $value): string {
            $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $read === false ? $value : $read->format('j M Y');
        };

        return implode(', ', array_filter([
            $from === null ? null : 'from '.$day($from),
            $before === null ? null : 'before '.$day($before),
        ]));
    }
}
