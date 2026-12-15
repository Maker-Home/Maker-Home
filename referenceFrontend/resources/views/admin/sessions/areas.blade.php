{{--
    The areas a session books (docs/design.md EVT-25), as each form that gives a session its times asks
    them: a table of rows, each an area with the part of the session it is held for, From and Until, with Remove on each and
    "+ Add area" under them (<x-repeater>, admin.events.areaRow). Both times left empty hold the area for
    the whole session. Shown while Location is An area, where `shownWithPlace` is true, drawn by
    the Location the form is drawn with, `placeTypeNow` (<x-fits>); a form that holds every class in areas
    (Schedule a class, Ask to move, the offer's acceptance) draws it always.

    $form is the form's name and $faults the page's faults; $prefix the dotted path of the rows (`areas`);
    $rows the rows by their place, each `areaId`, `startsAt`, `endsAt`, `shownStartsAt`, `shownEndsAt`, as
    drawn or as typed, none where it has none; $areaChoices the areas offered, by id, a retired one the
    session books already among them.
--}}
@php
    $cells = ['areaId', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
@endphp
<x-fits class="mb-3" data-testid="areaRows" :when="($shownWithPlace ?? false) ? 'place[type]:'.\App\ApiClient\SessionPlaceType::Area->value : null" :current="$placeTypeNow ?? null">
    <p class="form-label mb-1">Areas</p>
    <p class="form-hint mt-0">Leave both empty to hold the area for the whole session. Name the area that is the way in for the whole session: a door held for a part is shut outside it.</p>
    @if (is_string($faults->fieldFor($form, $prefix)))
        <div class="invalid-feedback d-block" data-testid="areaRowsRefused">{{ $faults->fieldFor($form, $prefix) }}</div>
    @endif
    <x-repeater :name="$prefix" thing="area" :rows="$rows" :blank="array_fill_keys($cells, '')" row="admin.sessions.areaRow" testid="areaRow" :columns="['Area' => 'text', 'From' => 'text', 'Until' => 'text']"
                :with="['form' => $form, 'faults' => $faults, 'prefix' => $prefix, 'areaChoices' => $areaChoices]" />
</x-fits>
