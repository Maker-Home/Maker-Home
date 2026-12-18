<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ApiPool;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\SavedView;
use App\Enums\ListFilterType;
use App\Http\Controllers\Admin\Reports\ReportViews;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Support\Ids;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Makes the bar over an admin list ({@see ListBar}) from the list's declaration and its query as its
 * reader kept it (docs/design.md ADM-1, SEC-10). A filter, the search, an order or a built-in view on a field
 * the person is not shown, by the permissions the contract names for it, is drawn disabled where it would
 * stand, saying that they do not have permission for it, and sends nothing: its field is in no form and its
 * record choices are not read; the API still refuses it. For
 * a list with a report, Views also lists the person's own saved views of it and those other people share,
 * as `listSavedViews` answers them to every person who may open the list, each read through the list's reader,
 * in one list by name. The open view is the saved view the address names by its id (`view`), where it is
 * one the person is listed; otherwise the view whose query equals the address's, the page left out: a
 * built-in view first, then one of the person's own, then a shared one. It is never stored. Every pill's
 * fields belong to the bar's one form, so nothing is sent until Apply. The choices of a record are read
 * when the page opens only where the address sets the filter, to name its value; otherwise its pill offers
 * them when it is opened, fetched then from the list's choices (App\Http\Controllers\Admin\Lists\ShowListChoices),
 * the link to which shows them on a page of their own with script off. A filter another page set has no pill: the form carries it in a hidden
 * field, a built-in view's link and Clear all keep it, and a built-in view is open by equality with it
 * left out. A day of a range taken as moments goes to the report as the moment it begins in the
 * organization's time zone, and comes back from a saved view as its day. A range the operation also
 * takes by a preset offers its modes ({@see BarRange}) beside a custom range, with the days each covers today
 * worked out for the person's eye; the preset is sent, kept by a view and carried by stepping as the one
 * preset, and a quarter chosen by name as its days. A list of one record's, as a
 * discount code's claims, has a route that takes the record's id: the list's reader takes it from the path,
 * the bar draws nothing for it, every address the bar builds carries it, and Views lists only the saved
 * views of that record. A person's pill names the person chosen: the signed-in person's own name with no
 * call, another's read once where the person may see people, and otherwise "Unknown person". A filter offered only beside another
 * ({@see ListFilter::onlyWith()}) is drawn disabled where it would stand while the address does not set that
 * other, saying its own words in place of the kit's sentence, which a missing permission still says first;
 * it is dropped from the query where that other is dropped for want of a permission. A choice with a default
 * ({@see ListFilter::byDefault()}) draws its default chosen in place of Any while the address sets none.
 */
final readonly class ListBars
{
    /** What Views says while no view is open. */
    public const string VIEWS = 'Views';

    /** What Sort says while the list is in its default order. */
    public const string SORT = 'Sort';

    /** The first choice of a menu, which clears the filter. */
    public const string ANY = 'Any';

    /** What a person's pill says of the signed-in person, where it offers them. */
    public const string ME = 'Me';

    /** What a person's pill says of a person whose name cannot be read. */
    public const string UNKNOWN_PERSON = 'Unknown person';

    /** What the link of a person's pill to the search of the roll says. */
    public const string FIND_PERSON = 'Find a person…';

    /** The heading of a range's presets from the start of today's period. */
    public const string TO_DATE = 'Period to date';

    /** The heading of a range's presets of today's whole period. */
    public const string THIS_PERIOD = 'This period';

    /** The heading of a range's presets of the whole period before today's. */
    public const string PREVIOUS_PERIOD = 'Previous period';

    /** The shape of an id the API gives. */
    private const string ID = Ids::REGEX;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person is shown.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  Container  $container  Makes the readers of a record's choices.
     * @param  ReportViews  $savedViews  The saved views of the list's report.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of a range taken as moments is in.
     * @param  OrganizationDays  $days  Today, from which a preset's days are counted for the person's eye.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Container $container,
        private ReportViews $savedViews,
        private OrganizationTime $time,
        private OrganizationDays $days,
    ) {}

    /** What the link of a record's pill to its choices says, where they are fetched when it is opened. */
    public const string SHOW_CHOICES = 'Show choices…';

    /**
     * Ask, in the request's pool, for what the bar reads, so the page sends it with the list's own read
     * and the organization in one round: the saved views of the list's report, and the choices of each
     * filter of a record whose pill is drawn and whose value the address sets, to name it. It sends nothing;
     * {@see bar()} then reads each from its call. Who is calling is read first, alone, since every read after
     * it needs it.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     */
    public function ask(ListDeclaration $list, ListQuery $query): void
    {
        // Who is calling, alone and first: the bar may read nothing beside the list, which needs it.
        $this->access->token();
        if ($list->report !== null) {
            $this->savedViews->ask($list->report, mine: false);
        }
        foreach ($list->filters as $filter) {
            if (in_array($filter->field, $list->routeParameters, true) || $filter->elsewhere || ! $this->shown($filter->shownWith)
                || ($filter->onlyWith !== null && $query->get($filter->onlyWith) === null)) {
                continue;
            }
            if ($filter->type === ListFilterType::Record && $filter->records !== null && $query->get($filter->field) !== null) {
                $reader = $this->container->make($filter->records);
                if ($reader instanceof RecordChoices) {
                    $reader->ask();
                }
            }
        }
    }

    /**
     * The bar over the list as its address stands.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     * @param  ?string  $view  The open view the address names (`view`), as the address gives it: a saved
     *                         view's id or a built-in view's key; null for none.
     * @param  array<string, string>  $alongside  Fields of the page's own address that are not the list's, for a
     *                                            list on a record's page: the list the page was opened from, so
     *                                            the page keeps its stepping. Every link and form of the bar that
     *                                            leads to the page carries them; the list's own address, which a
     *                                            view keeps, and a row's link do not.
     */
    public function bar(ListDeclaration $list, ListQuery $query, ?string $view = null, array $alongside = []): ListBar
    {
        $fixed = self::fixed($list, $query);
        $route = fn (array $fields, bool $absolute = true, bool $withPage = true): string => $this->urls->route($list->routeName, [...$fixed, ...$fields, ...($withPage ? $alongside : [])], $absolute);
        $saved = $this->saved($list, $fixed);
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
        $url = fn (array $changes): string => $route([...$query->with($changes), ...$hint]);
        $here = $route([...$query->withoutPage(), ...$hint], false, false);
        $pills = [];
        $more = [];
        $elsewhere = [];
        // Filters that choose among the same records (a program registered for, completed, not completed) read them once for the bar,
        // and only where the address sets one of them, to name its value; the others' pills fetch them when opened.
        $readFor = [];
        foreach ($list->filters as $filter) {
            if ($filter->type === ListFilterType::Record && $filter->records !== null && $query->get($filter->field) !== null) {
                $readFor[$filter->records] = true;
            }
        }
        $read = [];
        $records = function (ListFilter $filter) use (&$read, $readFor): ?array {
            return $filter->records === null || ! isset($readFor[$filter->records]) ? null : ($read[$filter->records] ??= $this->records($filter));
        };
        foreach ($list->filters as $filter) {
            if (in_array($filter->field, $list->routeParameters, true) || ($filter->elsewhere && ! $this->shown($filter->shownWith))) {
                continue;
            }
            if (! $this->shown($filter->shownWith)) {
                $disabled = new BarPill($filter->field, $filter->label, $filter->label, false, ! $filter->shown, [], [], null, disabled: true);
                if ($filter->shown) {
                    $pills[] = $disabled;
                } else {
                    $more[] = $disabled;
                }

                continue;
            }
            if ($filter->onlyWith !== null && $query->get($filter->onlyWith) === null) {
                $waiting = new BarPill($filter->field, $filter->label, $filter->label, false, ! $filter->shown, [], [], null, disabled: true, reason: $filter->onlyWithWords);
                if ($filter->shown) {
                    $pills[] = $waiting;
                } else {
                    $more[] = $waiting;
                }

                continue;
            }
            if ($filter->elsewhere) {
                $value = $query->get($filter->field);
                if ($value !== null) {
                    $elsewhere[] = new BarSetElsewhere($filter->field, $filter->label, $value, $url([$filter->field => null]));
                }

                continue;
            }
            $pill = $this->pill($filter, $query, $url, $here, $records);
            if ($filter->shown || $pill->set) {
                $pills[] = $pill;
            } else {
                $more[] = $pill;
            }
        }
        $openName = $named->name ?? $namedBuiltIn?->name;
        $open = $named?->id;
        $keptElsewhere = [];
        foreach ($elsewhere as $one) {
            $keptElsewhere[$one->field] = $one->value;
        }
        $builtIn = [];
        foreach ($list->views as $builtInView) {
            if (! $this->viewShown($list, $builtInView)) {
                $builtIn[] = new BarLink($builtInView->name, '', false, true);

                continue;
            }
            $current = $builtInView === $namedBuiltIn || ($openName === null && $query->without([...array_keys($keptElsewhere), ...array_keys($fixed)])->equals($builtInView->query));
            $openName = $current ? $builtInView->name : $openName;
            $builtIn[] = new BarLink($builtInView->name, $route([...$builtInView->query, ...$keptElsewhere, ListDeclaration::VIEW => $builtInView->key()]), $current);
        }
        $queries = [];
        foreach ($saved as $one) {
            $queries[$one->id] = ListReader::read($list, $list->viewQuery($one->parameters, $one->sort, $this->time->zone()), $fixed)->withoutPage();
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
                $one->etag,
            );
        }
        $search = $list->search;
        $from = $route([...$query->values, ...$hint], false, false);
        $kept = [...$keptElsewhere, ...$fixed];

        return new ListBar(
            $route([]),
            match (true) {
                $search === null => null,
                $this->shown($search->shownWith) => new BarField($search->field, $search->label, $query->get($search->field) ?? '', 'search'),
                default => new BarField($search->field, $search->label, '', 'search', true),
            },
            $openName === null ? self::VIEWS : 'View: '.$openName,
            $builtIn,
            $rows,
            $hint[ListDeclaration::VIEW] ?? null,
            $openOwn === null ? null : $this->urls->route('admin.listViews.update', ['savedViewId' => $openOwn->id]),
            $list->report === null ? null : $this->urls->route('admin.listViews.create', [ListUrl::FIELD => $here]),
            $this->sortPill($list, $query),
            $pills,
            $more,
            array_diff_key($query->withoutPage(), [ListDeclaration::SORT => true], $kept) !== [] || $hint !== [] ? $route([...$keptElsewhere, ...($query->get(ListDeclaration::SORT) === null ? [] : [ListDeclaration::SORT => $query->get(ListDeclaration::SORT)])]) : null,
            strlen($from) <= ListUrl::LENGTH ? [ListUrl::FIELD => $from] : [],
            $here,
            $elsewhere,
            $openOwn->etag ?? '',
            $alongside,
        );
    }

    /**
     * What a row's link to a record adds to its query, for a list that draws no bar: the list's address, its
     * page included, where it may be carried ({@see ListUrl}), as {@see bar()} gives it to a list that
     * draws one, so the record's page steps through the list and Back leads to the page it was opened from.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     * @return array<string, string>
     */
    public function from(ListDeclaration $list, ListQuery $query): array
    {
        $from = $this->urls->route($list->routeName, [...self::fixed($list, $query), ...$query->values], false);

        return strlen($from) <= ListUrl::LENGTH ? [ListUrl::FIELD => $from] : [];
    }

    /**
     * The query without each field the person is not shown, by the permissions the contract names for it:
     * a filter's, the search's, or an order's; and a filter offered only beside another so dropped
     * ({@see ListFilter::onlyWith()}). A field a parameter of the list's route names, the record
     * whose list it is, is never dropped: the API decides, and its refusal is shown above the list.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     */
    public function shownOnly(ListDeclaration $list, ListQuery $query): ListQuery
    {
        $hidden = [];
        foreach ($query->values as $field => $value) {
            if (in_array($field, $list->routeParameters, true)) {
                continue;
            }
            $shownWith = match ($field) {
                ListDeclaration::CURSOR => [],
                ListDeclaration::SORT => $list->order($value)->shownWith ?? [],
                default => $list->filterOf($field)->shownWith ?? [],
            };
            if (! $this->shown($shownWith)) {
                $hidden[] = $field;
            }
        }
        $kept = $query->without($hidden);
        $waiting = [];
        foreach ($list->filters as $filter) {
            if ($filter->onlyWith !== null && $kept->get($filter->onlyWith) === null) {
                $waiting[] = $filter->field;
            }
        }

        return $waiting === [] ? $kept : $kept->without($waiting);
    }

    /**
     * Whether the person is shown a filter's field, so may set it: it asks no permission beyond the list's,
     * or they hold one of those it asks.
     *
     * @param  ListFilter  $filter  The filter.
     */
    public function shows(ListFilter $filter): bool
    {
        return $this->shown($filter->shownWith);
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
     * @return ?string The mended address; null where the address needs no mending. A list on a record's
     *                 page keeps the record in its path, so a value of it in the query is mended away.
     */
    public function mended(ListDeclaration $list, array $asked, ListQuery $query, ?string $view): ?string
    {
        $kept = self::kept($query, $view);
        $sorted = array_diff_key($kept, array_flip($list->routeParameters));
        ksort($sorted);
        ksort($asked);

        return $asked === $sorted ? null : $this->urls->route($list->routeName, $kept);
    }

    /**
     * The list's address as kept: its query, its page and the open view.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  The query as kept.
     * @param  ?string  $view  The open view's id or key; null for none.
     */
    public function url(ListDeclaration $list, ListQuery $query, ?string $view): string
    {
        return $this->urls->route($list->routeName, self::kept($query, $view));
    }

    /**
     * The values of the parameters of the list's route, the record whose list it is, as its reader took
     * them from the path; none for most lists.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  Its query, as its reader kept it.
     * @return array<string, string>
     */
    private static function fixed(ListDeclaration $list, ListQuery $query): array
    {
        $fixed = [];
        foreach ($list->routeParameters as $parameter) {
            $value = $query->get($parameter);
            if ($value !== null) {
                $fixed[$parameter] = $value;
            }
        }

        return $fixed;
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
     * for each order, drawn disabled where the person is not shown it.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  ListQuery  $query  The list's query.
     * @return ?BarPill Null where the list declares no order.
     */
    private function sortPill(ListDeclaration $list, ListQuery $query): ?BarPill
    {
        if ($list->orders === []) {
            return null;
        }
        $value = $query->get(ListDeclaration::SORT);
        $text = self::SORT;
        $choices = [new BarChoice('', 'Default', $value === null)];
        foreach ($list->orders as $order) {
            $shown = $this->shown($order->shownWith);
            $current = $shown && $value === $order->value;
            $text = $current ? self::SORT.': '.$order->label : $text;
            $choices[] = new BarChoice($order->value, $order->label, $current, ! $shown);
        }

        return new BarPill(ListDeclaration::SORT, self::SORT, $text, $value !== null, false, $choices, [], null);
    }

    /**
     * One filter's pill.
     *
     * @param  ListFilter  $filter  The filter.
     * @param  ListQuery  $query  The list's query.
     * @param  \Closure(array<string, ?string>): string  $url  The list's address with some fields changed.
     * @param  string  $here  The list's address as it stands, its path and query without the page, which the search of the roll is given.
     * @param  \Closure(ListFilter): ?array<string, string>  $records  The choices of a record's filter, read once for the bar for each reader where the address sets a filter it reads for; null where none is set.
     */
    private function pill(ListFilter $filter, ListQuery $query, \Closure $url, string $here, \Closure $records): BarPill
    {
        $values = array_map($query->get(...), $filter->fields());
        $set = array_filter($values, static fn (?string $value): bool => $value !== null) !== [];
        $remove = ! $filter->shown && $set ? $url(array_fill_keys($filter->fields(), null)) : null;
        if ($filter->type === ListFilterType::Days) {
            return self::rangePill($filter, $query, $remove, $this->days->now()->setTime(0, 0));
        }
        if (! $filter->type->isMenu()) {
            $value = $query->get($filter->field) ?? '';

            return new BarPill($filter->field, $filter->label, $set ? $filter->label.': '.$value : $filter->label, $set, ! $filter->shown, [], [new BarField($filter->field, $filter->label, $value, 'text')], $remove);
        }
        if ($filter->type === ListFilterType::Person) {
            return $this->personPill($filter, $query, $remove, $here);
        }
        $value = $values[0] ?? null;
        // A record's choices are read only to name a value the address sets; otherwise they are fetched when the pill is opened.
        $read = $filter->type === ListFilterType::Record ? $records($filter) : null;
        $fetched = $filter->type === ListFilterType::Record && $read === null;
        $choices = $filter->type === ListFilterType::Record ? ($read ?? []) : $filter->choices;
        // A choice with a default holds it while the address sets none, so its radio sends nothing and stands for Any.
        $default = $filter->default;
        $radios = $default === null ? [new BarChoice('', self::ANY, $value === null)] : [];
        foreach ($choices as $choice => $label) {
            $radios[] = (string) $choice === $default ? new BarChoice('', $label, $value === null) : new BarChoice((string) $choice, $label, $value === (string) $choice);
        }
        $chosen = $choices[$value ?? $default ?? ''] ?? null;
        $choicesFrom = $fetched ? new BarLink(self::SHOW_CHOICES, $this->urls->route('admin.listViews.choices', [ListUrl::FIELD => $here, 'field' => $filter->field]), false, false) : null;

        return new BarPill($filter->field, $filter->label, $chosen === null ? $filter->label : $filter->label.': '.$chosen, $set, ! $filter->shown, $radios, [], $remove, choicesFrom: $choicesFrom);
    }

    /**
     * A person's pill: its radios "Any", "Me" where it offers it, its fixed choices, and, while it is set to
     * another, the person chosen, by name; and "Find a person…", the search of the roll, drawn disabled for a
     * person who may not list people.
     *
     * @param  ListFilter  $filter  The filter, of a person.
     * @param  ListQuery  $query  The list's query.
     * @param  ?string  $remove  The list's address without it, where it can be removed; null otherwise.
     * @param  string  $here  The list's address as it stands, which the search of the roll is given.
     */
    private function personPill(ListFilter $filter, ListQuery $query, ?string $remove, string $here): BarPill
    {
        $value = $query->get($filter->field);
        $radios = [new BarChoice('', self::ANY, $value === null)];
        $me = $filter->me ? $this->access->id() : null;
        if ($me !== null) {
            $radios[] = new BarChoice($me, self::ME, $value === $me);
        }
        foreach ($filter->choices as $choice => $label) {
            $radios[] = new BarChoice((string) $choice, $label, $value === (string) $choice);
        }
        $name = match (true) {
            $value === null => null,
            $value === $me => self::ME,
            isset($filter->choices[$value]) => $filter->choices[$value],
            default => $this->personName($value),
        };
        if ($value !== null && $value !== $me && ! isset($filter->choices[$value])) {
            $radios[] = new BarChoice($value, (string) $name, true);
        }
        $find = new BarLink(
            self::FIND_PERSON,
            $this->urls->route('admin.listViews.people', [ListUrl::FIELD => $here, 'field' => $filter->field]),
            false,
            ! $this->access->mayCall('listPeople'),
        );

        return new BarPill($filter->field, $filter->label, $name === null ? $filter->label : $filter->label.': '.$name, $value !== null, ! $filter->shown, $radios, [], $remove, find: $find);
    }

    /**
     * The name of the person a person's pill is set to: the signed-in person's own, with no call; another's,
     * read once, where the person may see people; otherwise {@see UNKNOWN_PERSON}.
     *
     * @param  string  $personId  The person's id, as the address holds it.
     */
    private function personName(string $personId): string
    {
        if ($personId === $this->access->id()) {
            return $this->access->name() ?? self::UNKNOWN_PERSON;
        }
        if (! $this->access->mayOpenPerson($personId)) {
            return self::UNKNOWN_PERSON;
        }
        $person = $this->pool->readPerson($personId)->answer();

        return $person instanceof Person ? $person->displayName : self::UNKNOWN_PERSON;
    }

    /**
     * The saved views of the list's report the person is listed: their own and those others share, by
     * name. Every person who may open the list keeps views of it. On a record's page, only the views of
     * that record: those whose parameter of the record is its id. None where the list has no report, or
     * the API refuses.
     *
     * @param  ListDeclaration  $list  The list.
     * @param  array<string, string>  $fixed  The record whose list it is, by the parameters of the list's route; none for most lists.
     * @return list<SavedView>
     */
    private function saved(ListDeclaration $list, array $fixed): array
    {
        if ($list->report === null) {
            return [];
        }
        $views = $this->savedViews->of($list->report, mine: false);
        if (! is_array($views)) {
            return [];
        }
        $views = array_values(array_filter($views, static function (SavedView $one) use ($fixed): bool {
            foreach ($fixed as $field => $value) {
                if (($one->parameters[$field] ?? null) !== $value) {
                    return false;
                }
            }

            return true;
        }));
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
     * Whether the person is shown a field: it asks no permission beyond the list's, or they may make one of
     * the calls that show it. A permission named in place of an operation is the contract's `x-shownWith`
     * as data, held where the person's permissions name it.
     *
     * @param  list<PermissionKey|string>  $shownWith  What shows it, each an operation's id or a permission.
     */
    private function shown(array $shownWith): bool
    {
        foreach ($shownWith as $shows) {
            if ($this->access->allows($shows)) {
                return true;
            }
        }

        return $shownWith === [];
    }

    /**
     * A range of days' pill, as every list's bar draws it and the kit's sample list too: its two day fields, "From" and "To", or "Before" where the second is the day
     * the range ends before; and where the operation takes a preset, its panel of modes, a preset or Custom
     * range. It says the preset by name ("Raised: Last 14 days", "Quarter to date", "Last quarter"), the
     * quarter where the days are exactly one calendar quarter ("Raised: Q3 2026"), or the days the range
     * includes ("Raised: Oct 1 – Oct 15", "from Oct 1", "until Oct 15"), a range that ends before a day
     * saying the day before it.
     *
     * @param  ListFilter  $filter  The filter, a range of days.
     * @param  ListQuery  $query  The list's query.
     * @param  ?string  $remove  The list's address without it, where it can be removed; null otherwise.
     * @param  \DateTimeImmutable  $today  Today, at its start, in the organization's time zone.
     */
    public static function rangePill(ListFilter $filter, ListQuery $query, ?string $remove, \DateTimeImmutable $today): BarPill
    {
        $from = $query->get($filter->field);
        $until = $query->get((string) $filter->until);
        $preset = $filter->preset === null ? null : $query->preset($filter->preset);
        $fields = [
            new BarField($filter->field, 'From', $from ?? '', 'date'),
            new BarField((string) $filter->until, $filter->lastDayIncluded ? 'To' : 'Before', $until ?? '', 'date'),
        ];
        $day = static function (?string $value, \DateTimeZone $zone): ?\DateTimeImmutable {
            $read = $value === null ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);

            return $read === false ? null : $read;
        };
        $last = $day($until, $today->getTimezone());
        $last = $filter->lastDayIncluded ? $last : $last?->modify('-1 day');
        $first = $day($from, $today->getTimezone());
        $quarterName = $preset === null && $first !== null && $last !== null ? PresetDays::quarterOf($first, $last) : null;
        $shown = match (true) {
            $preset !== null => $preset->label(),
            $quarterName !== null => $quarterName,
            $from !== null || $until !== null => PresetDays::range($first, $last, $today),
            default => null,
        };
        if ($filter->preset === null) {
            $range = new BarRange(null, [], true, $fields, $today->format('Y'), $filter->lastDayIncluded);

            return new BarPill($filter->field, $filter->label, $shown === null ? $filter->label : $filter->label.': '.$shown, $shown !== null, ! $filter->shown, [], [], $remove, $range);
        }
        $named = ['today' => '', 'yesterday' => ''];
        foreach (DatePreset::PERIODS as $period) {
            $named[strtolower($period).'ToDate'] = self::TO_DATE;
        }
        foreach (['this' => self::THIS_PERIOD, 'last' => self::PREVIOUS_PERIOD] as $start => $group) {
            foreach (DatePreset::PERIODS as $period) {
                $named[$start.$period] = $group;
            }
        }
        $modes = [];
        foreach ($named as $value => $group) {
            $one = DatePreset::of($value);
            $modes[] = new BarRangeMode($value, $group === self::TO_DATE ? $one->unit : $one->label(), $one->label(), $group, PresetDays::words($one, $today), $value === $preset?->value);
        }
        $counted = $preset?->type === DatePresetType::Count ? $preset : DatePreset::of('last'.BarRange::OPENING_COUNT.BarRange::OPENING_UNIT);
        $quarters = [];
        foreach (PresetDays::quarters($today) as [$name, $start, $end]) {
            $quarters[] = new BarRangeQuarter(
                substr($name, 3).'Q'.substr($name, 1, 1),
                $name,
                $start->format('Y-m-d'),
                ($filter->lastDayIncluded ? $end : $end->modify('+1 day'))->format('Y-m-d'),
                PresetDays::range($start, $end, $today),
                $name === $quarterName,
            );
        }
        $quarter = $quarterName !== null && array_filter($quarters, static fn (BarRangeQuarter $one): bool => $one->selected) !== [];
        $range = new BarRange(
            $filter->preset,
            $modes,
            $preset === null && ! $quarter,
            $fields,
            $today->format('Y'),
            $filter->lastDayIncluded,
            $today->format('Y-m-d'),
            $preset?->type === DatePresetType::Count,
            (string) $counted->count,
            $counted->unit,
            PresetDays::words($counted, $today),
            $quarters,
            $quarter,
        );

        return new BarPill($filter->field, $filter->label, $shown === null ? $filter->label : $filter->label.': '.$shown, $shown !== null, ! $filter->shown, [], [], $remove, $range);
    }
}
