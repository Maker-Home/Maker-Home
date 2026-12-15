{{--
    The facts of a session, each a label and its value (<x-facts.fact>), as a list a screen reader reads
    as names and values: four in a row, two by two on a phone and in a panel of one side. `testid`
    names it for the tests.

        <x-facts>
            <x-facts.fact label="When" :value="[$day, $hours]" />
            <x-facts.fact label="Seats" :value="$seats" attention />
        </x-facts>

    Classes: .mh-facts, .mh-facts__list, .mh-fact, .mh-fact__label, .mh-fact__value.
--}}
@props(['testid' => 'facts'])
<div {{ $attributes->class(['mh-facts']) }} data-testid="{{ $testid }}">
    <dl class="mh-facts__list">
        {{ $slot }}
    </dl>
</div>
