{{--
    The kit's group The calendar (App\Enums\KitGroup::Calendar), in the reference's own layout
    (<x-layouts.reference>): the calendar with sample lines counted from $today ($sessions) and a time an
    area is taken by a private session ($busyTimes, App\Support\Kit\ComponentSamples), with its views and a
    card beside it; then as every page draws it until sessions can be read, empty, and with a filter on that
    nothing matches. It is an <x-kit.part>.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.reference :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="calendar" testid="calendars" :usage="['feed' => 'what the calendar\'s feed read', 'sessions, categories, today, query, page' => 'the same, one by one', 'busyTimes' => 'times taken by private sessions', 'unavailable' => 'the server could not be read', 'views' => 'List, Month and Week', 'signedIn' => 'offers Mine', 'title, id' => 'its heading', 'first, slot' => 'the cards beside it', 'x-calendar.list' => 'the days and their lines', 'x-calendar.month' => 'a month, small or big', 'x-calendar.session' => 'one line', 'x-calendar.busy' => 'a time taken']" :pages="['Home', 'Member home', 'Classes']">
        <p class="mh-kit-part__line">With sample sessions, and as every page draws it until sessions can be read: empty, and with a filter on that nothing matches.</p>
        <x-calendar :sessions="$sessions" :busy-times="$busyTimes" :today="$today" id="sampleCalendar" title="Sample calendar" testid="sampleCalendar" views>
            <x-card title="Members pay less" id="sampleMembersCard" level="3">
                <p class="text-secondary">Members take most classes at a lower price.</p>
                <x-button :href="$here">Sign in</x-button>
            </x-card>
        </x-calendar>
        <x-calendar :today="$today" :query="new \App\Support\Calendar\CalendarQuery()" id="emptyCalendar" title="An empty calendar" testid="emptyCalendar" class="mt-4" />
        <x-calendar :today="$today" :query="new \App\Support\Calendar\CalendarQuery(show: [\App\Enums\CalendarShow::Classes])" id="filteredCalendar" title="A calendar filtered to nothing" testid="filteredCalendar" class="mt-4" />
    </x-kit.part>
</x-layouts.reference>
