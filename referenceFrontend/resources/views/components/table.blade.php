{{--
    A table that is a table on a wide screen and a stack of blocks on a phone (under 62rem): there, each
    row is a block whose first cell is its title, each other cell a line "heading: value", a cell marked
    `data-minor` is left out, and the row's actions come last, as buttons. The component writes the
    headings: `headings` are the columns' headings in order, and each cell of the rows (the slot, `<tr>`
    elements) is given its column's (App\Support\Kit\TableCells). `actions` says the last column holds
    the row's actions; its heading is read by a screen reader alone, and is Actions where the page gives
    it none. Between a phone and a wide desktop
    (62rem to 90rem) the table shrinks to fit its card, with tighter, smaller cells and headings and
    statuses that wrap, and leaves nothing out; a cell marked `data-break` holds one long string, an email
    address, and breaks inside it where it must.

    `scroll` is for the two tables that cannot stack (the roles against the areas, an entry's changes in
    the audit trail): the table scrolls sideways inside its own box, which can be reached by the keyboard,
    and its first column stays in view. `wide` is for a table of many columns that still stacks on a phone
    (the list of people): from 62rem, where it is a table, it scrolls sideways inside the same box where it
    is wider than its card, so the page never does. Where it is a table, a column shrinks and its words
    wrap down to one minimum width, so a cell never wraps word by word; only once every column is at it
    does a `wide` table scroll. `label` names the table for a screen reader. `card`
    drops the table's own frame inside a card. A `foot` slot is drawn as the table's <tfoot>, under every
    row, as a row of totals across the rows: the component gives its cells their headings as it gives the rows'
    (`data-label`), its first a heading of the row (`<th scope="row">`), so on a phone it stacks and pads as
    a row does, and between a phone and a wide desktop it shrinks as a row does.
--}}
@props(['headings', 'label', 'actions' => false, 'scroll' => false, 'wide' => false, 'card' => true, 'caption' => null])
@php
    $last = count($headings) - 1;
    $rows = \App\Support\Kit\TableCells::labelled((string) $slot, array_values($headings), $actions);
    $footRows = isset($foot) ? \App\Support\Kit\TableCells::labelled((string) $foot, array_values($headings), $actions) : null;
@endphp
@if ($scroll || $wide)
    <div class="mh-table-box" tabindex="0" role="region" aria-label="{{ $label }}, which scrolls sideways {{ $scroll ? 'on a narrow screen' : 'where it is wider than the page' }}">
@endif
<table {{ $attributes->class(['table', 'table-vcenter', 'mh-table', 'card-table' => $card, 'mh-table--scroll' => $scroll, 'mh-table--wide' => $wide]) }} @unless ($scroll) aria-label="{{ $label }}" @endunless>
    @if ($caption !== null)
        <caption class="visually-hidden">{{ $caption }}</caption>
    @endif
    <thead>
        <tr>
            @foreach (array_values($headings) as $index => $heading)
                @if ($actions && $index === $last)
                    <th scope="col"><span class="visually-hidden">{{ $heading === '' ? \App\Support\Kit\TableCells::ACTIONS : $heading }}</span></th>
                @else
                    <th scope="col">{{ $heading }}</th>
                @endif
            @endforeach
        </tr>
    </thead>
    <tbody>
        {!! $rows !!}
    </tbody>
    @if ($footRows !== null)
        <tfoot>{!! $footRows !!}</tfoot>
    @endif
</table>
@if ($scroll || $wide)
    </div>
@endif
