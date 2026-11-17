{{--
    The roster: the list of who is registered, one <x-roster.row> for each, in the order the page gives
    them. `label` names the list for a screen reader; `testid` names it for the tests.

        <x-roster label="Registered">
            <x-roster.row name="Sample Person" :check-in="$checkIn" :completion="$completion" />
        </x-roster>

    Classes: .mh-roster.
--}}
@props(['label' => 'Registered', 'testid' => 'roster'])
<ul {{ $attributes->class(['mh-roster']) }} aria-label="{{ $label }}" data-testid="{{ $testid }}">
    {{ $slot }}
</ul>
