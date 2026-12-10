{{--
    The kit's group The calendar (App\Enums\KitGroup::Calendar), in the layout of the face $face names
    (App\Support\Admin\Face): the calendar with sample lines counted from $today ($events) and a time an
    area is taken by a private event ($busyTimes, App\Support\Kit\ComponentSamples), with its views and a
    card beside it; then as every page draws it until events can be read, empty, and with a filter on that
    nothing matches. It is an <x-kit.part>: its guide, its samples and where it stands.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="calendarsTitle" testid="calendars" tag="x-calendar" :pages="['Home', 'Classes']">
        <x-slot:not>Classes to compare side by side: <x-kit.link part="tableTitle">a table</x-kit.link>. Nor a calendar the server could not give: it says it cannot be shown, never that nothing is on.</x-slot:not>
        <x-slot:how>It draws the lines it is given by day, as a list, a month or a week, and filters none itself: its chips choose what is asked for. A card beside it stands in its slot.</x-slot:how>
        <p class="mh-kit-part__line">With sample events, and as every page draws it until events can be read: empty, and with a filter on that nothing matches.</p>
        <x-calendar :events="$events" :busy-times="$busyTimes" :today="$today" id="sampleCalendar" title="Sample calendar" testid="sampleCalendar" views>
            <x-card title="Members pay less" id="sampleMembersCard" level="3">
                <p class="text-secondary">Members take most classes at a lower price.</p>
                <x-button :href="$here">Sign in</x-button>
            </x-card>
        </x-calendar>
        <x-calendar :today="$today" :query="new \App\Support\Calendar\CalendarQuery()" id="emptyCalendar" title="An empty calendar" testid="emptyCalendar" class="mt-4" />
        <x-calendar :today="$today" :query="new \App\Support\Calendar\CalendarQuery(show: [\App\Enums\CalendarShow::Classes])" id="filteredCalendar" title="A calendar filtered to nothing" testid="filteredCalendar" class="mt-4" />
    </x-kit.part>
</x-layouts.face>
