{{--
    The groups of a catalog of classes (App\Support\Portal\ClassCatalog, POR-8), on the visitor's Classes page
    and the member's: the chips (<x-chips>, $chips), All and then one for each group, each redrawing the part
    $part in place; then each group ($groups), A to Z and "Other classes" last, its heading with how many it
    holds and its cards in the kit's grid, each drawn by the view $cardView with $card and $lazy, a picture
    loaded late past the first few; a group with nothing coming says so under its heading. Where no group is
    drawn and nothing else stands on the page ($more false): with the search, a view or a group set, "No
    results." with Show all classes, and otherwise "No classes to show".
--}}
@use('App\Support\Admin\SystemWords')
@if (count($chips) > 1)
    <x-chips class="mb-3" label="Groups of classes" :chips="$chips" :target="$part" data-testid="classesGroups" />
@endif
@if ($groups === [] && ! $more)
    @if ($chosen->narrowed())
        <x-empty icon="calendar-event" testid="classesEmpty">
            No results.
            <x-slot:action><a href="{{ $page }}" data-mh-target="{{ $part }}" data-testid="classesShowAll">Show all classes</a></x-slot:action>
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
            <x-empty icon="calendar-event" testid="classesGroupEmpty">No classes of {{ $group['name'] }} {{ $chosen->coming ? 'coming up' : 'to show' }}.</x-empty>
        @else
            <x-grid class="mh-classes__grid">
                @foreach ($group['cards'] as $card)
                    @include($cardView, ['card' => $card, 'lazy' => $loop->parent->index > 0 || $loop->index > 3])
                @endforeach
            </x-grid>
        @endif
    </section>
@endforeach
