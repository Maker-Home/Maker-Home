{{--
    The visitor's Classes page (App\Http\Controllers\Public\Classes\ShowClasses), in the public layout, with
    a sign-in that comes back to the person's own Classes page. The kit's head, its title and under it how
    many classes there are ($count, each course once). Then one part (ShowClasses::LIST), which a view, the
    search and a chip each redraw in place, and which a course's page opened over it redraws when it closes:

    - the bar: Views, All classes or Coming up (<x-dropdown>), and the search by name, a GET form that keeps
      the view and the group. It is drawn with the list bar's classes and not by <x-list-bar>, which reads a
      person's saved views, since a visitor has none;
    - the chips (<x-chips>): All, then one for each group;
    - each group, A to Z and "Other classes" last, its heading with how many it holds and its courses as
      tiles in the kit's grid (<x-course-tile>); a group with nothing coming says so under its heading;
    - the fold at the end, "Courses looking for an instructor", a <details> that opens with script off, with
      its line, the one button Interested in teaching, which signs the visitor in and comes back to the
      member's form (EVT-41), and each course as a compact row: its picture small, its name and its groups.

    Where nothing is to show, "No classes to show"; with the search, a view or a group set and nothing found,
    "No results." with Show all classes; where the courses cannot be read ($unavailable), that they cannot be
    shown now, with the server's words where it gave some.
--}}
@use('App\Enums\ButtonVariant')
@use('App\Http\Controllers\Public\Classes\ShowClasses')
@use('App\Support\Admin\SystemWords')
<x-layouts.public :title="ShowClasses::TITLE" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo">
    <x-page-header :title="ShowClasses::TITLE">{{ $unavailable === null ? SystemWords::count($count, 'class', 'classes') : '' }}</x-page-header>
    <div id="publicClasses" class="mh-classes" data-mh-part>
        <div class="mh-bar" data-testid="classesBar">
            <div class="mh-bar__row">
                <x-dropdown :label="$coming ? 'Coming up' : 'All classes'" variant="soft" testid="classesViews">
                    @foreach ($views as $view)
                        <x-dropdown.item :href="$view['href']" :target="ShowClasses::LIST" :current="$view['current']">{{ $view['label'] }}</x-dropdown.item>
                    @endforeach
                </x-dropdown>
                <form method="get" action="{{ $page }}" class="mh-bar__main" role="search" aria-label="Search classes" data-testid="classesSearch" data-mh-target="{{ ShowClasses::LIST }}">
                    @if ($coming)
                        <input type="hidden" name="{{ ShowClasses::VIEW }}" value="{{ ShowClasses::COMING }}">
                    @endif
                    @if ($chosen !== null)
                        <input type="hidden" name="{{ ShowClasses::GROUP }}" value="{{ $chosen }}">
                    @endif
                    <x-field :field="ShowClasses::SEARCH" id="classesSearchWords" type="search" label="Search classes" hide-label :value="$search" width="medium"
                             placeholder="Search classes" autocomplete="off" maxlength="100" class="mh-bar__search">
                        <x-slot:suffix><x-button :variant="ButtonVariant::Secondary" testid="classesSearchSend">Search</x-button></x-slot:suffix>
                    </x-field>
                </form>
            </div>
        </div>
        @if ($unavailable !== null)
            <x-empty icon="calendar-event" testid="classesUnavailable">
                The classes cannot be shown now. {{ $unavailable !== '' ? $unavailable : 'Try again in a minute.' }}
            </x-empty>
        @else
            @if (count($chips) > 1)
                <x-chips class="mb-3" label="Groups of classes" :chips="$chips" :target="ShowClasses::LIST" data-testid="classesGroups" />
            @endif
            @if ($groups === [] && $fold === [])
                @if ($search !== '' || $chosen !== null || $coming)
                    <x-empty icon="calendar-event" testid="classesEmpty">
                        No results.
                        <x-slot:action><a href="{{ $page }}" data-mh-target="publicClasses" data-testid="classesShowAll">Show all classes</a></x-slot:action>
                    </x-empty>
                @else
                    <x-empty icon="calendar-event" testid="noClasses">No classes to show</x-empty>
                @endif
            @endif
            @foreach ($groups as $group)
                <section class="mh-classes__group" aria-labelledby="classesGroup{{ $loop->index }}" data-testid="classesGroup">
                    <div class="mh-classes__head">
                        <h2 id="classesGroup{{ $loop->index }}">{{ $group['name'] }}</h2>
                        <span class="text-secondary">{{ SystemWords::count(count($group['cards']), 'class', 'classes') }}</span>
                    </div>
                    @if ($group['cards'] === [])
                        <x-empty icon="calendar-event" testid="classesGroupEmpty">No classes of {{ $group['name'] }} {{ $coming ? 'coming up' : 'to show' }}.</x-empty>
                    @else
                        <x-grid class="mh-classes__grid">
                            @foreach ($group['cards'] as $card)
                                <x-course-tile :card="$card" :target="ShowClasses::LIST" :lazy="$loop->parent->index > 0 || $loop->index > 3" />
                            @endforeach
                        </x-grid>
                    @endif
                </section>
            @endforeach
            @if ($fold !== [])
                <details class="card mh-classes__fold" data-testid="classesFold">
                    <summary class="mh-classes__fold-head">
                        <span class="mh-classes__fold-title">Courses looking for an instructor ({{ SystemWords::number(count($fold)) }})</span>
                        <span class="text-secondary">Not scheduled until someone can teach them</span>
                    </summary>
                    <div class="mh-classes__fold-teach">
                        <x-button :variant="ButtonVariant::Soft" :href="$teach" testid="interestedInTeaching" data-mh-page>Interested in teaching</x-button>
                    </div>
                    <ul class="list-unstyled mb-0">
                        @foreach ($fold as $card)
                            <li class="mh-classes__fold-row" data-testid="classesFoldRow">
                                <span class="mh-classes__fold-picture">
                                    @if ($card->picture !== null)
                                        <img src="{{ $card->picture['path'] }}" width="{{ $card->picture['width'] }}" height="{{ $card->picture['height'] }}" alt="" loading="lazy">
                                    @else
                                        <span class="mh-course-tile__placeholder"><x-icon name="calendar-event" /></span>
                                    @endif
                                </span>
                                <span class="mh-classes__fold-words">
                                    <a href="{{ $card->href }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Classes\ShowClasses::LIST }}">{{ $card->name }}</a>
                                    <span class="text-secondary">{{ $card->categories === [] ? ShowClasses::OTHER_NAME : implode(', ', array_column($card->categories, 'name')) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        @endif
    </div>
</x-layouts.public>
