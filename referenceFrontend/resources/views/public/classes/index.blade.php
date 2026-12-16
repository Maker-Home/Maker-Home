{{--
    The visitor's Classes page (App\Http\Controllers\Public\Classes\ShowClasses), in the public layout, with
    a sign-in that comes back to the person's own Classes page. The kit's head, its title and under it how
    many classes there are ($count, each program once). Then one part (ShowClasses::LIST), which a view, the
    search and a chip each redraw in place:

    - the bar (public.classes.bar): Views, All classes or Coming up, and the search by name;
    - the chips and the groups (public.classes.groups), A to Z and "Other classes" last, each program a tile
      (public.classes.tile), a link to the program's own page; both are the catalog's (App\Support\Portal\ClassCatalog),
      as the member's Classes page draws them;
    - the fold at the end, "Programs looking for an instructor", a <details> that opens with script off, with
      its line, the one button Interested in teaching, which signs the visitor in and comes back to the
      member's form (EVT-41), and each program as a compact row: its picture small, its name and its groups.

    Where nothing is to show, "No classes to show"; with the search, a view or a group set and nothing found,
    "No results." with Show all classes; where the programs cannot be read ($unavailable), that they cannot be
    shown now, with the server's words where it gave some.
--}}
@use('App\Enums\ButtonVariant')
@use('App\Http\Controllers\Public\Classes\ShowClasses')
@use('App\Support\Portal\ClassCatalog')
@use('App\Support\Admin\SystemWords')
<x-layouts.public :title="ShowClasses::TITLE" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo" :canonical="route('public.classes')" :description="'Every class taught at '.$organizationName.', by category, with the dates coming up.'">
    <x-page-header :title="ShowClasses::TITLE">{{ $unavailable === null ? SystemWords::count($count, 'class', 'classes') : '' }}</x-page-header>
    <div id="publicClasses" class="mh-classes" data-mh-part>
        @include('public.classes.bar', ['part' => ShowClasses::LIST])
        @if ($unavailable !== null)
            <x-empty icon="calendar-event" testid="classesUnavailable">
                The classes cannot be shown now. {{ $unavailable !== '' ? $unavailable : 'Try again in a minute.' }}
            </x-empty>
        @else
            @include('public.classes.groups', ['part' => ShowClasses::LIST, 'cardView' => 'public.classes.tile', 'more' => $fold !== []])
            @if ($fold !== [])
                <details class="card mh-classes__fold" data-testid="classesFold">
                    <summary class="mh-classes__fold-head">
                        <span class="mh-classes__fold-title">Programs looking for an instructor ({{ SystemWords::number(count($fold)) }})</span>
                        <span class="text-secondary">Not scheduled until someone can teach them</span>
                    </summary>
                    <div class="mh-classes__fold-teach">
                        <x-button :variant="ButtonVariant::Soft" :href="$teach" testid="interestedInTeaching" data-mh-page>Interested in teaching</x-button>
                    </div>
                    <ul class="list-unstyled mb-0">
                        @foreach ($fold as $card)
                            <li class="mh-classes__fold-row" data-testid="classesFoldRow">
                                <span class="mh-classes__fold-picture">
                                    <x-picture :picture="$card->picture" public lazy icon="calendar-event" tile-class="mh-program-tile__placeholder" />
                                </span>
                                <span class="mh-classes__fold-words">
                                    <a href="{{ $card->href }}" data-mh-page>{{ $card->name }}</a>
                                    <span class="text-secondary">{{ $card->categories === [] ? ClassCatalog::OTHER_NAME : implode(', ', array_column($card->categories, 'name')) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        @endif
    </div>
</x-layouts.public>
