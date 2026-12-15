{{--
    A group of fields read as the rows of a table (docs/codingStandards.md, Pages): a legend heads it, one
    line of words stands under the legend, and a table (<x-table>) names each row in its first column and
    holds the row's field in its second, as the deadlines before a start each stand on a row of their own.
    `label` is the legend, read to a screen reader alone with `hideLabel`, as where the card's title says the same words; `line` the words under it, and `headings` the two columns' headings. The slot
    holds the rows (<x-field-table.row>), each with one field drawn with `hideLabel`, since its row's
    heading says it, and where the row has one, a tick that belongs to it beside the field; a refusal of a
    field stands under it in its row. The `top` slot, where given, stands under the line and above the
    table, as a switch that decides whether the rows can be typed in. `noPermission` draws the whole group disabled, with the kit's one
    sentence under the line, so nothing in it is sent; `disabled` draws it disabled with no sentence, as
    a record that may no longer change it. `shownWhen` and `current` are <x-fits>'s `when` and `current`,
    where the group stands only while a choice of its form fits it. On a phone the table stacks as the
    kit's tables do, each row a block headed by its name. `testid` names the group for the tests.

        <x-field-table label="Registration and cancellation" line="Set on the Session settings page." :headings="['Before the session starts', 'Until']">
            <x-field-table.row label="Registration closes" testid="closesRow">
                <x-time-before … field="registrationClosesHoursBefore" label="Registration closes" hide-label after="before" />
            </x-field-table.row>
        </x-field-table>

    Classes: .mh-field-table.
--}}
@props(['label', 'headings', 'hideLabel' => false, 'line' => null, 'noPermission' => false, 'disabled' => false, 'shownWhen' => null, 'current' => null, 'testid' => null])
<x-fits as="fieldset" :when="$shownWhen" :current="$current" :disabled="$noPermission || $disabled" class="mh-field-table mb-3" :data-testid="$testid">
    <legend @class(['form-label', 'visually-hidden' => $hideLabel])>{{ $label }}</legend>
    @if ($line !== null)
        <p class="form-hint mt-0 mb-2"@if ($testid !== null) data-testid="{{ $testid }}-line"@endif>{{ $line }}</p>
    @endif
    @if ($noPermission)
        <p class="form-hint mt-0 mb-2"@if ($testid !== null) data-testid="{{ $testid }}-noPermission"@endif>{{ \App\Support\Kit\NoPermission::WORDS }}</p>
    @endif
    @isset($top)
        {{ $top }}
    @endisset
    <x-table :headings="$headings" :label="$label" :card="false" class="mb-3">
        {{ $slot }}
    </x-table>
</x-fits>
