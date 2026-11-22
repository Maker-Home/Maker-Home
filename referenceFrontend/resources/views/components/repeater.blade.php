{{--
    A list of like rows a person adds to and removes from, inside a form (docs/codingStandards.md, Pages):
    an item's prices, a plan's terms. It draws the rows the record has, or one empty row where it has none,
    and under them one button, "+ Add" with the thing's name (`thing`, "price"), that adds one empty row in
    place. Each row has Remove, a button. public/assets/repeater.js, which every page loads, does both in
    place: Add copies the empty row from the <template> under the rows, its place written in where the
    template says App\Support\Kit\Repeater::PLACE, and Remove takes its row out, leaving one empty row
    where it took the last. With script off each button sends the form back, with the field
    App\Support\Kit\Repeater::FIELD naming what was pressed: the form's controller saves nothing and draws
    the form again with what was typed and one row more, or one row less
    (App\Services\Admin\FormOutcome::rowsChanged()). The buttons skip the form's own checks, so a field
    still to be filled does not hold them up.

    `name` is the rows' field (`prices`, each row's fields named `prices[<place>][...]`); `rows` the rows
    to draw, by their place, as the form's view reads them from the record or from what was typed; `blank`
    the values of an empty row; `row` the view that draws one row's fields, given `place`, `row` (its
    values) and everything in `with`; `testid` names each row for the tests. `disabled` is the id of the
    sentence that says why the person cannot add a row (the kit's sentence for a permission they lack):
    "+ Add" is then drawn disabled and described by it; null where they can.
--}}
@props(['name', 'thing', 'rows', 'blank', 'row', 'with' => [], 'testid' => null, 'disabled' => null])
@php
    // Each row's view is given only what its form passes in `with`: the props are kept under names of the
    // list's own and taken out of the scope the rows are drawn in, so that none reaches one of its fields.
    $repeater = ['name' => $name, 'thing' => $thing, 'blank' => $blank, 'view' => $row, 'with' => $with, 'testid' => $testid, 'disabled' => $disabled];
    $shown = $rows === [] ? [0 => $blank] : $rows;
    $next = max(array_map(intval(...), array_keys($shown))) + 1;
    unset($name, $thing, $rows, $blank, $row, $with, $testid, $disabled);
@endphp
<div class="mh-repeater" data-mh-repeater="{{ $repeater['name'] }}" data-mh-repeater-next="{{ $next }}">
    <div class="mh-repeater__rows" data-mh-repeater-rows>
        @foreach ($shown as $place => $values)
            @include('components.repeater.row', ['repeaterName' => $repeater['name'], 'repeaterPlace' => (string) $place, 'repeaterValues' => $values, 'repeaterView' => $repeater['view'], 'repeaterWith' => $repeater['with'], 'repeaterTestid' => $repeater['testid']])
        @endforeach
    </div>
    <template data-mh-repeater-template>
        @include('components.repeater.row', ['repeaterName' => $repeater['name'], 'repeaterPlace' => \App\Support\Kit\Repeater::PLACE, 'repeaterValues' => $repeater['blank'], 'repeaterView' => $repeater['view'], 'repeaterWith' => $repeater['with'], 'repeaterTestid' => $repeater['testid']])
    </template>
    <button type="submit" class="btn btn-outline-primary" name="{{ \App\Support\Kit\Repeater::FIELD }}" value="add {{ $repeater['name'] }}" formnovalidate data-mh-repeater-add{!! $repeater['disabled'] === null ? '' : ' disabled aria-describedby="'.e($repeater['disabled']).'"' !!}>+ Add {{ $repeater['thing'] }}</button>
</div>
