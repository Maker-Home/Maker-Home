{{--
    One row of <x-repeater>: the row's fields, drawn by the form's own view ($repeaterView, given `place`,
    `row` and $repeaterWith), and Remove, a button that sends the form back without the row where script is
    off (App\Support\Kit\Repeater). $repeaterPlace is the row's place, or App\Support\Kit\Repeater::PLACE in
    the template of an empty row; $repeaterValues its values; $repeaterName the rows' field; $repeaterTestid
    names the row for the tests; $repeaterOrdered marks it as a row public/assets/orderRows.js moves. Its own
    names carry the prefix, so that none of them reaches a field the row's view draws.
--}}
<div class="mh-repeater__row" data-mh-repeater-row @if ($repeaterOrdered ?? false) data-mh-order-row @endif @if ($repeaterTestid !== null) data-testid="{{ $repeaterTestid }}" @endif>
    <div class="mh-repeater__fields">
        @include($repeaterView, [...$repeaterWith, 'place' => $repeaterPlace, 'row' => $repeaterValues])
    </div>
    <button type="submit" class="btn btn-outline-secondary mh-repeater__remove" name="{{ \App\Support\Kit\Repeater::FIELD }}" value="remove {{ $repeaterName }} {{ $repeaterPlace }}" formnovalidate data-mh-repeater-remove>Remove</button>
</div>
