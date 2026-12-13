{{--
    One row of <x-field-table>: `label` names it in the first column, and the slot, its one field drawn
    with `hideLabel`, stands in the second. `shownWhen` and `current` are <x-fits>'s `when` and `current`,
    where the row stands only while a choice of its form fits it. `testid` names the row for the tests.

        <x-field-table.row label="Cancel for a full refund" testid="cancelRow">…</x-field-table.row>
--}}
@props(['label', 'shownWhen' => null, 'current' => null, 'testid' => null])
<x-fits as="tr" :when="$shownWhen" :current="$current" :data-testid="$testid">
    <th scope="row" class="fw-normal">{{ $label }}</th>
    <td>{{ $slot }}</td>
</x-fits>
