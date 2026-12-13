{{--
    The areas one meeting is held in (docs/design.md EVT-25), as each form that gives a meeting its times
    asks them: rows of an area with the part of the meeting it is held for, From and Until, with Remove on
    each and "+ Add area" under them (<x-repeater>, admin.events.meetingAreaRow). Both times left empty hold
    the area for the whole meeting. Shown while Location is An area, where `shownWithPlace` is true, drawn by
    the Location the form is drawn with, `placeTypeNow` (<x-fits>); a form that holds every class in areas
    (Schedule a class, Ask to move, the offer's acceptance) draws it always.

    $form is the form's name and $faults the page's faults; $prefix the dotted path of the rows
    (`meetings.0.areas`, `meetings.__place__.areas` in the template of an empty meeting, `areas` on the
    offer's acceptance); $rows the rows by their place, each `areaId`, `startsAt`, `endsAt`, `shownStartsAt`,
    `shownEndsAt`, as drawn or as typed, none where it has none; $areaChoices the areas offered, by id, a
    retired one the meeting holds already among them; $mark the text of an empty row's place: the inner mark
    inside a meeting's row, the outer one where the list stands alone.
--}}
@php
    $cells = ['areaId', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
@endphp
<x-fits class="mb-3" data-testid="meetingAreas" :when="($shownWithPlace ?? false) ? 'place[type]:'.\App\ApiClient\EventPlaceType::Area->value : null" :current="$placeTypeNow ?? null">
    <p class="form-label mb-1">Areas</p>
    <p class="form-hint mt-0">Leave both empty to hold the area for the whole meeting. Name the area that is the way in for the whole meeting: a door held for a part is shut outside it.</p>
    @if (is_string($faults->fieldFor($form, $prefix)))
        <div class="invalid-feedback d-block" data-testid="meetingAreasRefused">{{ $faults->fieldFor($form, $prefix) }}</div>
    @endif
    <x-repeater :name="$prefix" thing="area" :rows="$rows" :blank="array_fill_keys($cells, '')" row="admin.events.meetingAreaRow" testid="meetingAreaRow"
                :with="['form' => $form, 'faults' => $faults, 'prefix' => $prefix, 'areaChoices' => $areaChoices]" :mark="$mark" />
</x-fits>
