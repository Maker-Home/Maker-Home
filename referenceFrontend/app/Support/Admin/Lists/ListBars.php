<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\PermissionKey;
use App\ApiClient\SavedView;
use App\Enums\ListFilterType;
use App\Http\Controllers\Admin\Reports\ReportViews;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Makes the bar over an admin list ({@see ListBar}) from the list's declaration and its query as its
 * reader kept it (docs/design.md ADM-1, SEC-10). A filter, an order or a built-in view on a field the person
 * is not shown, by the permissions the contract names for it, is left out; the API still refuses it. For
 * a list with a report, Views also lists the person's own saved views of it and those other people share,
 * as `listSavedViews` answers them to every person who may open the list, each read through the list's reader,
 * in one list by name. The open view is the saved view the address names by its id (`view`), where it is
 * one the person is listed; otherwise the view whose query equals the address's, the page left out: a
 * built-in view first, then one of the person's own, then a shared one. It is never stored. Every pill's
 * fields belong to the bar's one form, so nothing is sent until Apply. The choices of a record are read
 * only where its pill is drawn. A filter another page set has no pill: the form carries it in a hidden
 * field, a built-in view's link and Clear all keep it, and a built-in view is open by equality with it
 * left out. A day of a range taken as moments goes to the report as the moment it begins in the
 * organization's time zone, and comes back from a saved view as its day. A list of one record's, as a
 * discount code's claims, has a route that takes the record's id: its page gives the bar the route's
 * parameters, and every address the bar builds carries them.
 */
final readonly class ListBars
{
    /** What Views says while no view is open. */
    public const string VIEWS = 'Views';

    /** What Sort says while the list is in its default order. */
    public const string SORT = 'Sort';

    /** The first choice of a menu, which clears the filter. */
    public const string ANY = 'Any';

    /** The shape of an id the API gives. */
    private const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  CurrentPerson  $access  What the person is shown.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  Container  $container  Makes the readers of a record's choices.
     * @param  ReportViews  $savedViews  The saved views of the list's report.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of a range taken as moments is in.
     */
    public function __construct(
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Container $container,
        private ReportViews $savedViews,
        private OrganizationTime $time,
    ) {}

    /**
     * The bar over the list as its address stands.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     * @param  ?string  $view  The open view the address names (`view`), as the address gives it: a saved
     *                         view's id or a built-in view's key; null for none.
     * @param  array<string, string>  $routeParameters  The parameters the list's route takes, the id of the
     *                                                  record whose list it is (a discount code's claims);
     *                                                  every address the bar builds carries them.
     */
    public function bar(ListDeclaration $list, ListQuery $query, ?string $view = null, array $routeParameters = []): ListBar
    {
        $zone = $this->time->zone();
        $route = fn (array $fields, bool $absolute = true): string => $this->urls->route($list->routeName, [...$routeParameters, ...$fields], $absolute);
        $saved = $this->saved($list);
        $named = null;
        foreach ($saved as $one) {
            $named = $one->id === $view ? $one : $named;
        }
        $namedBuiltIn = null;
        foreach ($list->views as $builtInView) {
            $namedBuiltIn = $builtInView->key() === $view && $this->viewShown($list, $builtInView) ? $builtInView : $namedBuiltIn;
        }
        $hint = match (true) {
            $named !== null => [ListDeclaration::VIEW => $named->id],
            $namedBuiltIn !== null => [ListDeclaration::VIEW => $namedBuiltIn->key()],
            default => [],
        };
        $address = fn (array $changes): string => $route([...$query->with($changes), ...$hint]);
        $pills = [];
        $more = [];
        $set = 0;
        $elsewhere = [];
        foreach ($list->filters as $filter) {
            if (! $this->shown($filter->shownWith)) {
                continue;
            }
            if ($filter->elsewhere) {
                $value = $query->get($filter->field);
                if ($value !== null) {
                    $elsewhere[] = new BarSetElsewhere($filter->field, $filter->label, $value, $address([$filter->field => null]));
                }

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
        $here = $route([...$query->withoutPage(), ...$hint], false);
        $openName = $named->name ?? $namedBuiltIn?->name;
        $open = $named?->id;
        $keptElsewhere = [];
        foreach ($elsewhere as $one) {
            $keptElsewhere[$one->field] = $one->value;
        }
        $builtIn = [];
        foreach ($list->views as $builtInView) {
            if ($this->viewShown($list, $builtInView)) {
                $current = $builtInView === $namedBuiltIn || ($openName === null && $query->without(array_keys($keptElsewhere))->equals($builtInView->query));
                $openName = $current ? $builtInView->name : $openName;
                $builtIn[] = new BarLink($builtInView->name, $route([...$builtInView->query, ...$keptElsewhere, ListDeclaration::VIEW => $builtInView->key()]), $current);
            }
        }
        $queries = [];
        foreach ($saved as $one) {
            $queries[$one->id] = ListReader::read($list, $list->viewQuery($one->parameters, $one->sort, $zone))->withoutPage();
        }
        foreach ([true, false] as $mine) {
            foreach ($saved as $one) {
                if ($openName === null && $one->yours->mayChange === $mine && $query->equals($queries[$one->id])) {
                    $openName = $one->name;
                    $open = $one->id;
                }
            }
        }
        $rows = [];
        $openOwn = null;
        foreach ($saved as $one) {
            $mine = $one->yours->mayChange;
            $at = ['savedViewId' => $one->id];
            $openOwn = $mine && $one->id === $open ? $one : $openOwn;
            $rows[] = new BarView(
                $one->id,
                $one->name,
                $route([...$queries[$one->id], ListDeclaration::VIEW => $one->id]),
                $one->id === $open,
                $mine,
                $one->shared,
                $mine ? null : $one->madeBy?->name,
                $mine ? $this->urls->route('admin.listViews.share', $at) : null,
                $mine ? $this->urls->route('admin.listViews.remove', $at) : null,
            );
        }
        $search = $list->search !== null && $this->shown($list->search->shownWith) ? $list->search : null;
        $from = $route([...$query->values, ...$hint], false);

        return new ListBar(
            $route([]),
            $search === null ? null : new BarField($search->field, $search->label, $query->get($search->field) ?? '', 'search'),
            $openName === null ? self::VIEWS : 'View: '.$openName,
            $builtIn,
            $rows,
            $hint[ListDeclaration::VIEW] ?? null,
            $openOwn === null ? null : $this->urls->route('admin.listViews.update', ['savedViewId' => $openOwn->id]),
            $list->report === null ? null : $this->urls->route('admin.listViews.create', [ListAddress::FIELD => $here]),
            $list->report === null ? null : new BarExport($list->report, $list->reportParameters($query, $zone), $query->get(ListDeclaration::SORT), $route([], false)),
            $this->sortPill($list, $query),
            $pills,
            $more,
            $set,
            array_diff_key($query->withoutPage(), [ListDeclaration::SORT => true], $keptElsewhere) !== [] || $hint !== [] ? $route([...$keptElsewhere, ...($query->get(ListDeclaration::SORT) === null ? [] : [ListDeclaration::SORT => $query->get(ListDeclaration::SORT)])]) : null,
            strlen($from) <= ListAddress::LENGTH ? [ListAddress::FIELD => $from] : [],
            $here,
            $elsewhere,
        );
    }

    /**
     * The query without each field the person is not shown, by the permissions the contract names for it:
     * a filter's, the search's, or an order's.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     */
    public function shownOnly(ListDeclaration $list, ListQuery $query): ListQuery
    {
        $hidden = [];
        foreach ($query->values as $field => $value) {
            $shownWith = match ($field) {
                ListDeclaration::CURSOR => [],
                ListDeclaration::SORT => $list->order($value)->shownWith ?? [],
                default => $list->filterOf($field)->shownWith ?? [],
            };
            if (! $this->shown($shownWith)) {
                $hidden[] = $field;
            }
        }

        return $query->without($hidden);
    }

    /**
     * Whether a value of the address's field of the open view ({@see ListDeclaration::VIEW}) can name a
     * view, read without asking the API: the shape of a saved view's id, or the key of a built-in view the
     * person is shown. Whether an id is a saved view the person is listed is known only once the bar is made.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  string  $view  The value.
     */
    public function namesView(ListDeclaration $list, string $view): bool
    {
        if (preg_match(self::ID, $view) === 1) {
            return true;
        }
        foreach ($list->views as $builtInView) {
            if ($builtInView->key() === $view && $this->viewShown($list, $builtInView)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the browser is sent where the reader had to mend the address: a field it dropped, an empty
     * one, or a value of the open view's field that names no view. The address then shows what is listed.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  array<array-key, mixed>  $asked  The address's query as the request gives it.
     * @param  ListQuery  $query  The query as kept, its fields the person is not shown dropped.
     * @param  ?string  $view  The open view's id or key kept from the address; null for none.
     * @param  array<string, string>  $routeParameters  The parameters the list's route takes, which the mended address carries.
     * @return ?string The mended address; null where the address needs no mending.
     */
    public function mended(ListDeclaration $list, array $asked, ListQuery $query, ?string $view, array $routeParameters = []): ?string
    {
        $kept = self::kept($query, $view);
        $sorted = $kept;
        ksort($sorted);
        ksort($asked);

        return $asked === $sorted ? null : $this->urls->route($list->routeName, [...$routeParameters, ...$kept]);
    }

    /**
     * The list's address as kept: its query, its page and the open view.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  The query as kept.
     * @param  ?string  $view  The open view's id or key; null for none.
     * @param  array<string, string>  $routeParameters  The parameters the list's route takes, which the address carries.
     */
    public function address(ListDeclaration $list, ListQuery $query, ?string $view, array $routeParameters = []): string
    {
        return $this->urls->route($list->routeName, [...$routeParameters, ...self::kept($query, $view)]);
    }

    /**
     * The fields of the address as kept, in its order.
     *
     * @param  ListQuery  $query  The query as kept.
     * @param  ?string  $view  The open view's id or key; null for none.
     * @return array<string, string>
     */
    private static function kept(ListQuery $query, ?string $view): array
    {
        $cursor = $query->get(ListDeclaration::CURSOR);

        return [...$query->with([]), ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor]), ...($view === null ? [] : [ListDeclaration::VIEW => $view])];
    }

    /**
     * The Sort pill: "Sort", or "Sort: " and the order chosen, with a radio for the list's own order and
     * for each order the person is shown.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  The list's query.
     * @return ?BarPill Null where the person is shown no order.
     */
    private function sortPill(ListDeclaration $list, ListQuery $query): ?BarPill
    {
        $shownOrders = array_values(array_filter($list->orders, fn (ListOrder $order): bool => $this->shown($order->shownWith)));
        if ($shownOrders === []) {
            return null;
        }
        $value = $query->get(ListDeclaration::SORT);
        $text = self::SORT;
        $choices = [new BarChoice('', 'Default', $value === null)];
        foreach ($shownOrders as $order) {
            $current = $value === $order->value;
            $text = $current ? self::SORT.': '.$order->label : $text;
            $choices[] = new BarChoice($order->value, $order->label, $current);
        }

        return new BarPill(ListDeclaration::SORT, self::SORT, $text, $value !== null, false, $choices, [], null);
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
        $remove = ! $filter->shown && $set ? $address(array_fill_keys($filter->fields(), null)) : null;
        if (! $filter->type->isMenu()) {
            $fields = $filter->type === ListFilterType::Days
                ? [new BarField($filter->field, 'From', $values[0] ?? '', 'date'), new BarField((string) $filter->until, $filter->lastDayIncluded ? 'Until' : 'Before', $values[1] ?? '', 'date')]
                : [new BarField($filter->field, $filter->label, $values[0] ?? '', 'text')];
            $shownValue = $filter->type === ListFilterType::Days ? self::days($values[0] ?? null, $values[1] ?? null, $filter->lastDayIncluded) : (string) ($values[0] ?? '');

            return new BarPill($filter->field, $filter->label, $set ? $filter->label.': '.$shownValue : $filter->label, $set, ! $filter->shown, [], $fields, $remove);
        }
        $choices = $filter->type === ListFilterType::Record ? $this->records($filter) : $filter->choices;
        $value = $values[0] ?? null;
        $radios = [new BarChoice('', self::ANY, $value === null)];
        foreach ($choices as $choice => $label) {
            $radios[] = new BarChoice((string) $choice, $label, $value === (string) $choice);
        }
        $chosen = $value === null ? null : ($choices[$value] ?? null);

        return new BarPill($filter->field, $filter->label, $chosen === null ? $filter->label : $filter->label.': '.$chosen, $set, ! $filter->shown, $radios, [], $remove);
    }

    /**
     * The saved views of the list's report the person is listed: their own and those others share, by
     * name. Every person who may open the list keeps views of it. None where the list has no report, or
     * the API refuses.
     *
     * @param  ListDeclaration  $list  The list.
     * @return list<SavedView>
     */
    private function saved(ListDeclaration $list): array
    {
        if ($list->report === null) {
            return [];
        }
        $views = $this->savedViews->of($list->report, mine: false);
        if (! is_array($views)) {
            return [];
        }
        usort($views, static fn (SavedView $one, SavedView $other): int => strcasecmp($one->name, $other->name));

        return $views;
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
     * A range of days as its pill says it: "from 3 Jan 2026", "before 9 Jan 2026" or, for a range through
     * its last day, "until 9 Jan 2026", or both.
     *
     * @param  ?string  $from  The first day, `Y-m-d`.
     * @param  ?string  $before  The day it ends before, or its last day, `Y-m-d`.
     * @param  bool  $through  Whether the second day is the last the range includes.
     */
    private static function days(?string $from, ?string $before, bool $through): string
    {
        $day = static function (string $value): string {
            $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $read === false ? $value : $read->format('j M Y');
        };

        return implode(', ', array_filter([
            $from === null ? null : 'from '.$day($from),
            $before === null ? null : ($through ? 'until ' : 'before ').$day($before),
        ]));
    }
}
