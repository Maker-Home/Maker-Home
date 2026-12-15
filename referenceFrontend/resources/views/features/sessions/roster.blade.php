{{--
    The roster: a list of people, one <x-feature::sessions.roster.row> for each, in the order the page gives them. `label`
    names the list for a screen reader; `testid` names it for the tests. Where `heading` is given, the
    list is one group of the roster ("Not here yet") and stands under a small heading with the group's
    `count`, in a section named by that heading: a page draws one such group for each state, so the next
    person is near the top. The section names itself for a guided tour as `testid` and "Group"
    (`data-mh-tour-target`, as the card's tour lights "waitingGroup" and "hereGroup").

        <x-feature::sessions.roster label="Registered">
            <x-feature::sessions.roster.row name="Sample Person" :check-in="$checkIn" />
        </x-feature::sessions.roster>

        <x-feature::sessions.roster heading="Not here yet" :count="2" testid="notHereYet">
            <x-feature::sessions.roster.row name="Sample Person" :check-in="$checkIn" />
        </x-feature::sessions.roster>

    Classes: .mh-roster, .mh-roster-group, .mh-roster-group__heading.
--}}
@props(['label' => 'Registered', 'testid' => 'roster', 'heading' => null, 'count' => null])
@if (is_string($heading) && $heading !== '')
    <section class="mh-roster-group" aria-labelledby="{{ $testid }}Heading" data-testid="{{ $testid }}Group" data-mh-tour-target="{{ $testid }}Group">
        <h2 class="mh-roster-group__heading" id="{{ $testid }}Heading">{{ $heading }}@if ($count !== null) ({{ (int) $count }})@endif</h2>
        <ul {{ $attributes->class(['mh-roster']) }} aria-labelledby="{{ $testid }}Heading" data-testid="{{ $testid }}">
            {{ $slot }}
        </ul>
    </section>
@else
    <ul {{ $attributes->class(['mh-roster']) }} aria-label="{{ $label }}" data-testid="{{ $testid }}">
        {{ $slot }}
    </ul>
@endif
