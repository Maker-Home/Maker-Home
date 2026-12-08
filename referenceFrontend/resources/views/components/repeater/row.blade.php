{{--
    One row of <x-repeater>: the row's fields, drawn by the form's own view ($repeaterView, given `place`,
    `row` and $repeaterWith), and Remove, a button that sends the form back without the row where script is
    off (App\Support\Kit\Repeater). $repeaterPlace is the row's place, or App\Support\Kit\Repeater::PLACE in
    the template of an empty row; $repeaterValues its values; $repeaterName the rows' field; $repeaterTestid
    names the row for the tests; $repeaterOrdered marks it as a row public/assets/orderRows.js moves. Its own
    names carry the prefix, so that none of them reaches a field the row's view draws.

    $repeaterSpan, given where the list is a table (the list's `columns`), is how many columns the table has:
    the row is then a <tbody> whose <tr> elements the view draws, given Remove's own cell as `remove` and the
    columns' count as `span`; null draws the row as a block of the view's fields with Remove beside them.
--}}
@if (($repeaterSpan ?? null) !== null)
    @php
        $repeaterRemove = \Illuminate\Support\Facades\Blade::render(
            '<td class="mh-repeater-table__actions"><x-button :name="$field" :value="$value" class="mh-repeater__remove" formnovalidate data-mh-repeater-remove>Remove</x-button></td>',
            ['field' => \App\Support\Kit\Repeater::FIELD, 'value' => 'remove '.$repeaterName.' '.$repeaterPlace],
        );
    @endphp
    <tbody data-mh-repeater-row @if ($repeaterTestid !== null) data-testid="{{ $repeaterTestid }}" @endif>
        @include($repeaterView, [...$repeaterWith, 'place' => $repeaterPlace, 'row' => $repeaterValues, 'span' => $repeaterSpan, 'remove' => new \Illuminate\Support\HtmlString($repeaterRemove)])
    </tbody>
@else
    <div class="mh-repeater__row" data-mh-repeater-row @if ($repeaterOrdered ?? false) data-mh-order-row @endif @if ($repeaterTestid !== null) data-testid="{{ $repeaterTestid }}" @endif>
        <div class="mh-repeater__fields">
            @include($repeaterView, [...$repeaterWith, 'place' => $repeaterPlace, 'row' => $repeaterValues])
        </div>
        <x-button :name="\App\Support\Kit\Repeater::FIELD" :value="'remove '.($repeaterName).' '.($repeaterPlace)" class="mh-repeater__remove" formnovalidate data-mh-repeater-remove>Remove</x-button>
    </div>
@endif
