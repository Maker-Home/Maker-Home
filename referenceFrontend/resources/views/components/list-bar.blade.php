{{--
    The bar over an admin list (docs/design.md ADM-1), the same for every list, drawn from what the list
    declares and its address (`bar`, an App\Support\Admin\Lists\ListBar). The first row: Views, with the
    list's built-in views under "Built-in", the button reading "View: Lapsed" while the address is that
    view's; the search box; Sort; and the slot `export`. The second row: a pill for each filter shown from
    the start, its label alone while not set and filled, "Standing: Lapsed", while set; then Add filter, a
    menu of the list's other filters; and Clear filters while any is set. On a phone the second row folds
    under "Filters", a link to the row's own id, which the stylesheet shows as the address's target, so it
    opens with script off; while a filter is set it is drawn open.

    Every menu is a <details> element, and each choice in it is a link to the list's address with that
    field set, at the first page, so a choice applies at once, with no Apply and with script off. The
    first choice, "Any", clears the filter. A range of days and text have a small form with Apply, which
    sends the rest of the address beside its fields. assets/menu.js closes an open menu on Escape or a
    press elsewhere. `label` names the list, for the search box and the bar.
--}}
@props(['bar', 'label', 'export' => null])
<div {{ $attributes->class(['mh-bar']) }} data-testid="listBar">
    <div class="mh-bar__row">
        @if ($bar->views !== [])
            <details class="mh-bar__menu" data-testid="views">
                <summary class="btn btn-outline-secondary">{{ $bar->viewButton }}<x-icon name="chevron-down" /></summary>
                <div class="mh-bar__list">
                    <p class="mh-bar__heading">Built-in</p>
                    @foreach ($bar->views as $view)
                        <a class="mh-bar__choice" href="{{ $view->href }}" @if ($view->current) aria-current="true" @endif>{{ $view->label }}</a>
                    @endforeach
                </div>
            </details>
        @endif
        @if ($bar->search !== null)
            <form method="get" action="{{ $bar->action }}" class="mh-bar__search" role="search" aria-label="Find {{ strtolower($label) }}" data-testid="listSearch">
                <label class="visually-hidden" for="bar-{{ $bar->search->name }}">{{ $bar->search->label }}</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="bar-{{ $bar->search->name }}" name="{{ $bar->search->name }}" value="{{ $bar->search->value }}" placeholder="{{ $bar->search->label }}" autocomplete="off">
                    <button type="submit" class="btn btn-primary">Find</button>
                </div>
                @foreach ($bar->searchKept as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
            </form>
        @endif
        @if ($bar->orders !== [])
            <details class="mh-bar__menu" data-testid="sort">
                <summary class="btn btn-outline-secondary">{{ $bar->sortButton }}<x-icon name="chevron-down" /></summary>
                <div class="mh-bar__list">
                    @foreach ($bar->orders as $order)
                        <a class="mh-bar__choice" href="{{ $order->href }}" @if ($order->current) aria-current="true" @endif>{{ $order->label }}</a>
                    @endforeach
                </div>
            </details>
        @endif
        @if ($export !== null && trim((string) $export) !== '')
            <div class="mh-bar__export">{{ $export }}</div>
        @endif
    </div>
    @if ($bar->pills !== [] || $bar->more !== [])
        <div @class(['mh-bar__filters', 'mh-bar__filters--open' => $bar->set > 0]) id="listBarFilters">
            <a class="mh-bar__open btn btn-outline-secondary" href="#listBarFilters" data-testid="filtersOpen">
                <x-icon name="filter" />
                Filters
                @if ($bar->set > 0)
                    <span class="badge bg-primary text-primary-fg ms-1">{{ $bar->set }} on</span>
                @endif
            </a>
            <div class="mh-bar__pills" role="group" aria-label="Filter the {{ strtolower($label) }}">
                @foreach ($bar->pills as $pill)
                    <details class="mh-bar__menu" data-testid="pill-{{ $pill->field }}">
                        <summary @class(['mh-pill', 'mh-pill--set' => $pill->set]) @if ($pill->set) aria-current="true" @endif>{{ $pill->text }}<x-icon name="chevron-down" /></summary>
                        <div class="mh-bar__list">
                            <x-list-bar.choices :pill="$pill" :action="$bar->action" />
                        </div>
                    </details>
                @endforeach
                @if ($bar->more !== [])
                    <details class="mh-bar__menu" data-testid="addFilter">
                        <summary class="mh-pill mh-pill--add">Add filter<x-icon name="chevron-down" /></summary>
                        <div class="mh-bar__list">
                            @foreach ($bar->more as $pill)
                                <div class="mh-bar__group" data-testid="more-{{ $pill->field }}">
                                    <p class="mh-bar__heading">{{ $pill->label }}</p>
                                    <x-list-bar.choices :pill="$pill" :action="$bar->action" without-any />
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif
                @if ($bar->clear !== null)
                    <a class="btn btn-link mh-bar__clear" href="{{ $bar->clear }}" data-testid="clearFilters">Clear filters</a>
                @endif
            </div>
        </div>
    @endif
</div>
