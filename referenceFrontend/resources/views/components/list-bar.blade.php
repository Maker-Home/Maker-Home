{{--
    The bar over an admin list (docs/design.md ADM-1), the same for every list, drawn from what the list
    declares and its address (`bar`, an App\Support\Admin\Lists\ListBar). One row, which wraps: Views; then
    the bar's one form, a GET to the list, which holds the search field, a pill for each filter shown from
    the start and for each other filter that is set, Add filter, Apply, and after Apply the Sort button, in the
    secondary color; then Clear all,
    a link to the list with no filter and no search, its order kept, while a filter, the search or a view
    is set. A list that offers nothing to set, no search, no filter with a pill and no order, draws no form.

    The one rule: nothing the person sets in the form is sent until Apply. Enter in a typed field is Apply.
    With script, Apply leaves out the fields left empty, so the address holds only what is set; with script
    off they are sent empty and the list mends the address by a redirect.
    A choice's pill opens a menu of radios, "Any" first; text opens its field; a range of days opens its
    panel, its two day fields and, where the list takes a preset, the modes beside them (list-bar/choices). Add
    filter holds the filters not shown, each with its own fields, so with script off they are set there
    and sent by Apply. A filter that was added carries "Remove filter", a link to the list's address
    without it. With script, assets/listBar.js rewrites a pill's words as a radio is picked and closes it,
    shows an added filter as a pill of its own, opened, and stages Remove filter, which offers the filter
    under Add filter again, each sending nothing. The form carries on the open view (`view`: a saved view's
    id, or a built-in view's key), which filters nothing, and each filter another page set, which has no
    pill and which the list's page says in a line of its own.

    A control whose field the person is not shown is drawn where it would stand, disabled, saying the kit's
    one sentence (App\Support\Kit\NoPermission::WORDS) as its title and, after its label, as words a screen
    reader reads: the search field, a pill shown from the start, an entry under Add filter, an order of
    Sort and a built-in view. It has no name, so it sends nothing. A filter offered only beside another that
    is not set is drawn so too, saying its own words in place of that sentence. A person's pill (list-bar/choices) offers
    "Find a person…", the kit's search of the roll in a modal; with script, assets/listBar.js puts the person
    picked there into the pill and closes the modal, sending nothing until Apply.

    Views sits outside the form, since its rows hold forms of their own. Its menu: the built-in views, each marked
    with a small gear whose hover text says what a built-in view is, read to a screen reader as the link's
    description, then
    a rule, then the person's own saved views and those others share in one list by name, the open one
    ticked; "No saved views yet" where there is none. A row of the person's own carries Share or Unshare,
    one press each, and "×", behind the kit's confirm box (<x-confirm-action>). Another person's reads
    "Shared by" and their name, in the muted style, or "Shared" where the API does not name them. At the
    foot: Save view, which saves the address's filters and order into the open view, while it is the
    person's own; then Save as new view…, a form's own page that opens in a modal. Every person who may
    open the list keeps views of it. With script each saves what the bar's form holds now, applied or not;
    with script off, the address as last applied. Every menu is a <details> element, so it opens with script off;
    assets/menu.js closes an open menu on Escape or a press elsewhere. On a phone the pills fold under
    "Filters", a link to their own id, which the stylesheet shows as the address's target; while a filter
    is set they are drawn open. `label` names the list, for the search field and the form.
    Last in the row stands the tour's "?" button (<x-tour.start>), and under the row the bar's guided tour
    (<x-tour auto>, App\Support\Admin\Lists\ListBarTour), the same for every list with the bar, so it
    starts by itself the first time a person opens any of them. Each control the tour lights says so with
    `data-mh-tour-target`; a step whose control is not drawn, or not shown, is left out, and a list with no
    saved views draws the tour without its step for Save view.

    The bar and the list's results are each a part of the page (public/assets/parts.js): the bar is drawn
    with the id `listBar` and the mark data-mh-part, and the page draws its results in
    <x-list-bar.results>. Apply, a view and Clear all name both (`target`, App\Support\Admin\Lists\ListBar::TARGET
    unless given), so the list is read and drawn again without loading the page and its address is added
    to the history. The form says the address the list stands at (data-mh-address, the bar's `address`), so
    the address added is the one the list itself writes, with no empty field. Where the list has Export,
    they redraw it too (`listExport`), so it exports what the list shows. Share, Unshare and the
    delete of a view redraw the bar alone. Save view, Share, Unshare and Delete each send back the view's
    version tag as the list of views read it, and name their view, so that after a refusal only that
    view's forms carry the tag that was sent (App\Support\Admin\RecordTags). Save view and Save as new view are pages of their own, as is
    Export (<x-admin.list-export>). With script off the bar is the plain GET form it always was.
--}}
@props(['bar', 'label', 'target' => \App\Support\Admin\Lists\ListBar::TARGET])
@php
    $words = \App\Support\Kit\NoPermission::WORDS;
    $from = \App\Support\Admin\Lists\ListAddress::FIELD;
    $form = 'listBarForm';
    $applies = $target === \App\Support\Admin\Lists\ListBar::TARGET && $bar->export !== null ? $target.' '.\App\Support\Admin\Lists\ListBar::EXPORT : $target;
    $builtIn = 'Built-in view. It comes with the system and can\'t be changed or deleted. To make your own, open it and save it as a new view.';
    $refusedView = old(\App\Http\Controllers\Admin\Lists\ListViewForms::VIEW_FIELD);
    $viewTag = static fn (string $id, string $etag): string => $refusedView === $id ? \App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, $etag) : $etag;
@endphp
<div {{ $attributes->class(['mh-bar']) }} data-testid="listBar" id="{{ \App\Support\Admin\Lists\ListBar::PART }}" data-mh-part data-mh-list-bar>
    <div class="mh-bar__row">
        @if ($bar->views !== [] || $bar->saved !== [] || $bar->saveAsNew !== null)
            <details class="mh-bar__menu" data-testid="views" data-mh-tour-target="barViews">
                <summary class="btn btn-outline-secondary">{{ $bar->viewButton }}<x-icon name="chevron-down" /></summary>
                <div class="mh-bar__list">
                    @if ($bar->views !== [])
                        <p class="visually-hidden" id="listBarBuiltIn">{{ $builtIn }}</p>
                    @endif
                    @foreach ($bar->views as $view)
                        @if ($view->disabled)
                            <span class="mh-bar__choice mh-bar__choice--disabled" aria-disabled="true" title="{{ $words }}" data-testid="builtInViewDisabled">{{ $view->label }}<span class="visually-hidden">, {{ $words }}</span></span>
                        @else
                            <a class="mh-bar__choice" href="{{ $view->href }}" data-mh-target="{{ $applies }}" aria-describedby="listBarBuiltIn" @if ($view->current) aria-current="true" @endif>{{ $view->label }}<span class="mh-bar__builtIn" title="{{ $builtIn }}" data-testid="builtInView"><x-icon name="settings" /><span class="visually-hidden">Built-in view</span></span></a>
                        @endif
                    @endforeach
                    @if ($bar->saveAsNew !== null)
                        @if ($bar->views !== [])
                            <hr class="mh-bar__divider">
                        @endif
                        @forelse ($bar->saved as $view)
                            <div class="mh-bar__view" data-testid="view-{{ $view->id }}">
                                <a class="mh-bar__choice" href="{{ $view->href }}" data-mh-target="{{ $applies }}" @if ($view->current) aria-current="true" @endif>{{ $view->label }}</a>
                                @if ($view->mine)
                                    <div class="mh-bar__view-actions">
                                        <form method="post" action="{{ $view->share }}" data-testid="shareView" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::PART }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="{{ \App\Http\Controllers\Admin\Lists\ShareListView::SHARED }}" value="{{ $view->shared ? '0' : '1' }}">
                                            <input type="hidden" name="{{ $from }}" value="{{ $bar->address }}">
                                            <input type="hidden" name="{{ \App\Http\Controllers\Admin\Lists\ListViewForms::VIEW_FIELD }}" value="{{ $view->id }}">
                                            <x-record-tag :etag="$viewTag($view->id, $view->etag)" />
                                            <button type="submit" class="btn btn-link btn-sm">{{ $view->shared ? 'Unshare' : 'Share' }}</button>
                                        </form>
                                        <x-confirm-action :id="'deleteView-'.$view->id" testid="deleteView" small label="×" title="Delete this view?" confirm="Delete" :action="$view->delete" method="delete" :keep="$bar->address" :level="3" :target="\App\Support\Admin\Lists\ListBar::PART" :etag="$viewTag($view->id, $view->etag)">
                                            <x-slot:fields><input type="hidden" name="{{ $from }}" value="{{ $bar->address }}"><input type="hidden" name="{{ \App\Http\Controllers\Admin\Lists\ListViewForms::VIEW_FIELD }}" value="{{ $view->id }}"></x-slot:fields>
                                            <p class="mb-0">{{ $view->label }}</p>
                                        </x-confirm-action>
                                    </div>
                                @else
                                    <span class="mh-bar__by text-secondary">{{ $view->by === null ? 'Shared' : 'Shared by '.$view->by }}</span>
                                @endif
                            </div>
                        @empty
                            <p class="mh-bar__empty text-secondary" data-testid="noSavedViews">No saved views yet</p>
                        @endforelse
                        <hr class="mh-bar__divider">
                        @if ($bar->saveView !== null)
                            <form method="post" action="{{ $bar->saveView }}" data-testid="saveView" data-mh-bar-save data-mh-page>
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="{{ $from }}" value="{{ $bar->address }}">
                                <input type="hidden" name="{{ \App\Http\Controllers\Admin\Lists\ListViewForms::VIEW_FIELD }}" value="{{ $bar->openView }}">
                                <x-record-tag :etag="$viewTag($bar->openView ?? '', $bar->saveViewEtag)" />
                                <button type="submit" class="mh-bar__choice btn btn-link">Save view</button>
                            </form>
                        @endif
                        <a class="mh-bar__choice" href="{{ $bar->saveAsNew }}" data-mh-modal data-mh-page data-mh-bar-save data-testid="saveAsNewView">Save as new view…</a>
                    @endif
                </div>
            </details>
        @endif
        @if ($bar->search !== null || $bar->pills !== [] || $bar->more !== [] || $bar->sort !== null)
            <form method="get" action="{{ $bar->action }}" class="mh-bar__main" id="{{ $form }}" role="search" aria-label="Filter the {{ strtolower($label) }}" data-testid="listForm" data-mh-target="{{ $applies }}" data-mh-address="{{ $bar->address }}">
                @if ($bar->openView !== null)
                    <input type="hidden" name="{{ \App\Support\Admin\Lists\ListDeclaration::VIEW }}" value="{{ $bar->openView }}">
                @endif
                @foreach ($bar->setElsewhere as $kept)
                    <input type="hidden" name="{{ $kept->field }}" value="{{ $kept->value }}">
                @endforeach
                @if ($bar->search !== null && $bar->search->disabled)
                    <div class="mh-bar__search" data-testid="listSearch" data-mh-tour-target="barSearch">
                        <label class="visually-hidden" for="bar-{{ $bar->search->name }}">{{ $bar->search->label }}<span>, {{ $words }}</span></label>
                        <input type="search" class="form-control" id="bar-{{ $bar->search->name }}" placeholder="{{ $bar->search->label }}" disabled title="{{ $words }}" data-testid="listSearchDisabled">
                    </div>
                @elseif ($bar->search !== null)
                    <div class="mh-bar__search" data-testid="listSearch" data-mh-tour-target="barSearch">
                        <label class="visually-hidden" for="bar-{{ $bar->search->name }}">{{ $bar->search->label }}</label>
                        <input type="search" class="form-control" id="bar-{{ $bar->search->name }}" name="{{ $bar->search->name }}" value="{{ $bar->search->value }}" placeholder="{{ $bar->search->label }}" autocomplete="off">
                    </div>
                @endif
                @if ($bar->pills !== [] || $bar->more !== [])
                    <div @class(['mh-bar__filters', 'mh-bar__filters--open' => $bar->set > 0]) id="listBarFilters">
                        <a class="mh-bar__open btn btn-outline-secondary" href="#listBarFilters" data-testid="filtersOpen" data-mh-tour-target="barFilters">
                            <x-icon name="filter" />
                            Filters
                            @if ($bar->set > 0)
                                <span class="badge bg-primary text-primary-fg ms-1">{{ $bar->set }} on</span>
                            @endif
                        </a>
                        <div class="mh-bar__pills" role="group" aria-label="Filter the {{ strtolower($label) }}" data-mh-pills>
                            @foreach ($bar->pills as $pill)
                                <x-list-bar.pill :pill="$pill" :tour-target="$loop->first ? 'barFilter' : null" />
                            @endforeach
                            @php($addable = array_filter($bar->more, static fn ($pill): bool => ! $pill->disabled))
                            @if ($bar->more !== [] || array_filter($bar->pills, static fn ($pill): bool => $pill->removable && ! $pill->disabled) !== [])
                                <details class="mh-bar__menu" data-testid="addFilter" data-mh-tour-target="barAddFilter" data-mh-add-menu>
                                    <summary class="mh-pill mh-pill--add">Add filter<x-icon name="chevron-down" /></summary>
                                    <div class="mh-bar__list">
                                        <p class="mh-bar__empty text-secondary" data-mh-add-empty @if ($addable !== []) hidden @endif>All filters added</p>
                                        @foreach ($bar->more as $pill)
                                            @if ($pill->disabled)
                                                <button type="button" class="mh-bar__choice btn btn-link" disabled title="{{ $pill->reason ?? $words }}" data-testid="more-{{ $pill->field }}">{{ $pill->label }}<span class="visually-hidden">, {{ $pill->reason ?? $words }}</span></button>
                                                @continue
                                            @endif
                                            <div class="mh-bar__group" data-testid="more-{{ $pill->field }}" data-mh-add="{{ $pill->field }}" data-label="{{ $pill->label }}">
                                                <button type="button" class="mh-bar__choice btn btn-link" data-mh-add-pick hidden>{{ $pill->label }}</button>
                                                <p class="mh-bar__heading" data-mh-add-heading>{{ $pill->label }}</p>
                                                <div class="mh-bar__fields" data-mh-add-fields>
                                                    <x-list-bar.choices :pill="$pill" />
                                                    <button type="button" class="btn btn-link btn-sm text-danger mh-bar__remove" data-mh-bar-remove hidden>Remove filter</button>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </details>
                            @endif
                        </div>
                    </div>
                @endif
                <button type="submit" class="btn btn-primary" data-testid="apply" data-mh-tour-target="barApply">Apply</button>
                @if ($bar->sort !== null)
                    <x-list-bar.pill :pill="$bar->sort" testid="sort" tour-target="barSort" secondary />
                @endif
            </form>
        @endif
        @if ($bar->clear !== null)
            <a class="btn btn-link mh-bar__clear" href="{{ $bar->clear }}" data-testid="clearAll" data-mh-tour-target="barClearAll" data-mh-target="{{ $applies }}">Clear all</a>
        @endif
        <x-tour.start />
    </div>
    <x-tour :tour="\App\Support\Admin\Lists\ListBarTour::tour($bar->saveAsNew !== null)" auto />
</div>
