{{--
    One row of <x-field-table>: `label` names it in the first column, and the slot, its one field drawn
    with `hideLabel`, stands in the second. The `tick` slot, where given, is a tick that belongs to the row
    (<x-field> of type checkbox), drawn after the field on the same line, and under it where the cell is
    short of room, as on a phone. `shownWhen` and `current` are <x-fits>'s `when` and `current`, where the
    row stands only while a choice of its form fits it, its tick with it; `notZero`, with `current`, is
    <x-fits>'s too, where the row stands only while a number field of its form is not 0. `testid` names the row for the tests.

        <x-field-table.row label="Cancel for a full refund" testid="cancelRow">…</x-field-table.row>
        <x-field-table.row label="Switch pricing level" testid="changeRow">
            <x-time-before … />
            <x-slot:tick><x-field … type="checkbox" label="Refund materials fee" /></x-slot:tick>
        </x-field-table.row>

    Classes: .mh-field-table__line.
--}}
@props(['label', 'shownWhen' => null, 'notZero' => null, 'current' => null, 'testid' => null])
<x-fits as="tr" :when="$shownWhen" :not-zero="$notZero" :current="$current" :data-testid="$testid">
    <th scope="row" class="fw-normal">{{ $label }}</th>
    @isset($tick)
        <td><div class="mh-field-table__line">{{ $slot }}{{ $tick }}</div></td>
    @else
        <td>{{ $slot }}</td>
    @endisset
</x-fits>
