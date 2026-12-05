{{--
    A row of two or three fields that belong together (docs/codingStandards.md, Pages): a city with its state
    and postal code, a contact's name with their phone and relationship, an email address beside a phone.
    Nothing else shares a row. The slot holds the fields (<x-field>), each as wide as its `width` says; the
    row stands them side by side with the kit's gap, each narrower where the row is short of room, and below
    the kit's small breakpoint they stand one under another. `testid` names the row for the tests.

        <x-field-row>
            <x-field … field="postalAddress.city" label="City" width="medium" />
            <x-field … field="postalAddress.region" label="State or region" width="short" />
        </x-field-row>

    Classes: .mh-field-row.
--}}
@props(['testid' => null])
<div {{ $attributes->class(['mh-field-row']) }}@if ($testid !== null) data-testid="{{ $testid }}"@endif>
    {{ $slot }}
</div>
