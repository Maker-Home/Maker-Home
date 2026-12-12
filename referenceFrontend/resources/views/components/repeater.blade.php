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
    "+ Add" is then drawn disabled and described by it; null where they can. `most`, where the list takes
    no more than so many rows, draws "+ Add" disabled once it holds that many, with `mostWords` under it
    saying so, and the script does the same as rows are added and removed; null for no limit. `ordered`
    marks each row for public/assets/orderRows.js, which draws Move up and Move down on each where there
    are two or more, and keeps each row's field of position (inside data-mh-order-position) in step; the
    row's title for those buttons' names is its field marked data-mh-order-title-field. `mark` is the text
    the template of an empty row carries where its place goes, App\Support\Kit\Repeater::PLACE by default; a
    list drawn inside a row of another (a meeting's areas inside the meetings) takes
    App\Support\Kit\Repeater::INNER_PLACE, so the outer list's Add writes its own place and leaves the inner
    one's, and its `name` is the dotted path of its rows (`meetings.0.areas`), which the buttons send.

    `columns`, given, draws the list as a table where each row is a line of cells under one head row (a
    course's pricing levels): the headings in order, each mapped to its column's width, `text` (the room
    left), `money` (a price) or `count` (a small number). The component adds the last column, for Remove,
    whose heading a screen reader alone reads. Each row is a <tbody>; the row's view draws its <tr> elements,
    each cell a <td> holding its fields, writes `remove`, Remove's own cell, as the last cell of its first
    <tr>, and gives a cell of a further <tr> under it, as a spanning cell, the colspan `span`. A field's label
    stays in the markup for a screen reader, the column's heading saying it on screen. Below 36rem, a phone,
    each row stands as a small bordered card, every field on its own line with its label. Not given, each
    row is a block of its fields with Remove beside them; `ordered` is for such rows alone.
    `columnsShownWhen`, by heading, stands a column only while a choice of the form fits it: each a rule
    (`when`) and the choice's value as the form is drawn (`current`), as <x-fits> takes them, which draws
    the heading; the row's view draws its cell of that column alike.
--}}
@props(['name', 'thing', 'rows', 'blank', 'row', 'with' => [], 'testid' => null, 'disabled' => null, 'most' => null, 'mostWords' => null, 'ordered' => false, 'mark' => \App\Support\Kit\Repeater::PLACE, 'columns' => null, 'columnsShownWhen' => []])
@php
    // Each row's view is given only what its form passes in `with`: the props are kept under names of the
    // list's own and taken out of the scope the rows are drawn in, so that none reaches one of its fields.
    $repeater = ['name' => $name, 'thing' => $thing, 'blank' => $blank, 'view' => $row, 'with' => $with, 'testid' => $testid, 'disabled' => $disabled, 'most' => $most, 'mostWords' => $mostWords, 'ordered' => $ordered, 'mark' => $mark, 'columns' => $columns, 'columnsShownWhen' => $columnsShownWhen];
    $shown = $rows === [] ? [0 => $blank] : $rows;
    $next = max(array_map(intval(...), array_keys($shown))) + 1;
    $full = $repeater['most'] !== null && count($shown) >= $repeater['most'];
    $mostId = $repeater['name'].'Most';
    $addDescribedBy = $repeater['disabled'] ?? ($full ? $mostId : null);
    $tabular = $repeater['columns'] !== null;
    $rowGiven = ['repeaterName' => $repeater['name'], 'repeaterView' => $repeater['view'], 'repeaterWith' => $repeater['with'], 'repeaterTestid' => $repeater['testid'], 'repeaterOrdered' => $repeater['ordered'], 'repeaterSpan' => $tabular ? count($repeater['columns']) + 1 : null];
    unset($name, $thing, $rows, $blank, $row, $with, $testid, $disabled, $most, $mostWords, $ordered, $mark, $columns, $columnsShownWhen);
@endphp
<div class="mh-repeater" data-mh-repeater="{{ $repeater['name'] }}" data-mh-repeater-mark="{{ $repeater['mark'] }}" data-mh-repeater-next="{{ $next }}"@if ($repeater['most'] !== null) data-mh-repeater-most="{{ $repeater['most'] }}"@endif @if ($repeater['ordered']) data-mh-order @endif>
    @if ($tabular)
        <table class="table table-vcenter mh-repeater-table" data-mh-repeater-rows>
            <thead>
                <tr>
                    @foreach ($repeater['columns'] as $heading => $width)
                        <x-fits as="th" scope="col" class="mh-repeater-table__col--{{ $width }}" :when="$repeater['columnsShownWhen'][$heading]['when'] ?? null" :current="$repeater['columnsShownWhen'][$heading]['current'] ?? null">{{ $heading }}</x-fits>
                    @endforeach
                    <th scope="col" class="mh-repeater-table__col--actions"><span class="visually-hidden">{{ \App\Support\Kit\TableCells::ACTIONS }}</span></th>
                </tr>
            </thead>
            @foreach ($shown as $place => $values)
                @include('components.repeater.row', [...$rowGiven, 'repeaterPlace' => (string) $place, 'repeaterValues' => $values])
            @endforeach
        </table>
    @else
        <div class="mh-repeater__rows" data-mh-repeater-rows>
            @foreach ($shown as $place => $values)
                @include('components.repeater.row', [...$rowGiven, 'repeaterPlace' => (string) $place, 'repeaterValues' => $values])
            @endforeach
        </div>
    @endif
    <template data-mh-repeater-template>
        @include('components.repeater.row', [...$rowGiven, 'repeaterPlace' => $repeater['mark'], 'repeaterValues' => $repeater['blank']])
    </template>
    <x-button :name="\App\Support\Kit\Repeater::FIELD" :value="'add '.$repeater['name']" formnovalidate data-mh-repeater-add :disabled="! ($repeater['disabled'] === null && ! $full)" :aria-describedby="$repeater['disabled'] === null && ! $full ? null : $addDescribedBy" :data-mh-repeater-withheld="$repeater['disabled'] !== null && $repeater['most'] !== null">+ Add {{ $repeater['thing'] }}</x-button>
    @if ($repeater['most'] !== null && $repeater['mostWords'] !== null)
        <p class="form-hint mb-0" id="{{ $mostId }}" data-mh-repeater-most-words data-testid="{{ $mostId }}"{{ $full ? '' : ' hidden' }}>{{ $repeater['mostWords'] }}</p>
    @endif
</div>
