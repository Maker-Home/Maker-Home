{{--
    The areas a session books, as each form that gives a session its times asks them: a table of rows, each an
    area with From and Until, Remove on each and "+ Add area" under them (EVT-25). $form is the form's name and
    $faults the page's faults; $prefix the dotted path of the rows; $rows the rows by their place, as drawn or
    as typed, none where it has none; $areaChoices the areas offered, by id, a retired one the session books
    already among them; `shownWithPlace` whether the table is shown only while Location is An area, drawn by
    `placeTypeNow`, the Location the form is drawn with, a form that holds every class in areas drawing it
    always. Both times left empty hold the area for the whole session.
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
