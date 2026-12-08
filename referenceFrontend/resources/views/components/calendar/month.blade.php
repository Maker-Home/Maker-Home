{{--
    A month of the calendar (App\Support\Calendar\CalendarMonth). Small, beside the list: it shows which
    days have something on, each a link to that day in the list, and today ringed. `big`, the events
    page's Month view: a box for each day, with its events' titles as links on a wide screen and a dot on
    a phone, where the list follows it. The arrows lead to the month before and after, as links.

    A day on which a line meets is marked; it is a link where a day of the list holds its line (`linked`: each
    such day as `Y-m-d`, to the day of the list that holds the line, which for a later meeting of a class is
    the day of its first), and in the big month every line is drawn on every day it meets on, so a class of several
    meetings stands on each.

    In the big month, each time an area is taken by a private event (`busyTimes`, EVT-26) is drawn on its
    day after the day's events as the words "Private event", no link, with when and where in its title and
    after the words for a screen reader. The marks of the small month are the events' alone.

    A day with events opens a popover (<x-popover>) that lists them, each its time and its title as a link
    to the event's own page: while the pointer rests on the day, while the keyboard's focus is on the small
    month's link of the day, and from a small button under the day's number that shows how many there
    are, which a touch presses and which stands where the screen has no pointer that rests. The small
    month is given `events` for it. With script off no
    popover opens and no button is drawn: the list and the big month hold every event.

    `id` names the month's heading; `prefix` is the calendar's own, which the list's days are named by.
    It is a group and not a region of the page, since every calendar on a page names the same month.
    Each line of the big month is a link to the event's own page, a page of its own, as a line of the list
    is. `stepTarget` names the parts the arrows redraw in place, the whole
    calendar, which are plain links where the page draws none of them.
--}}
@props(['month', 'id', 'prefix' => 'calendar', 'big' => false, 'events' => [], 'busyTimes' => [], 'linked' => [], 'previousHref', 'nextHref', 'stepTarget' => null])
@php
    $byDay = [];
    foreach ($events as $event) {
        foreach ($event->days as $eventDay) {
            $byDay[$eventDay][] = $event;
        }
    }
    $busyByDay = [];
    foreach ($busyTimes as $busy) {
        $busyByDay[$busy->day()][] = $busy;
    }
    $weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
@endphp
<div {{ $attributes->class(['card', 'mh-month', 'mh-month--big' => $big]) }} role="group" aria-labelledby="{{ $id }}">
    <div class="mh-month__head">
        <a class="mh-month__step" href="{{ $previousHref }}"@if ($stepTarget !== null) data-mh-target="{{ $stepTarget }}"@endif aria-label="{{ $month->previousTitle() }}"><x-icon name="chevron-left" /></a>
        <h3 class="mh-month__title" id="{{ $id }}">{{ $month->title() }}</h3>
        <a class="mh-month__step" href="{{ $nextHref }}"@if ($stepTarget !== null) data-mh-target="{{ $stepTarget }}"@endif aria-label="{{ $month->nextTitle() }}"><x-icon name="chevron-right" /></a>
    </div>
    <table class="mh-month__days">
        <thead>
            <tr>
                @foreach ($weekdays as $weekday)
                    <th scope="col"><span aria-hidden="true">{{ $big ? substr($weekday, 0, 3) : $weekday[0] }}</span><span class="visually-hidden">{{ $weekday }}</span></th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($month->weeks as $week)
                <tr>
                    @foreach ($week as $day)
                        @php
                            $dayClasses = ['mh-month__day', 'mh-month__day--out' => ! $day->inMonth, 'mh-month__day--on' => $day->on, 'mh-month__day--today' => $day->today];
                            $dayEvents = $byDay[$day->date->format('Y-m-d')] ?? [];
                            $popover = $dayEvents !== [] && $day->inMonth ? $id.'Day'.$day->date->format('Ymd') : null;
                            $dayWords = $day->date->format('l j F');
                            $popoverButton = \App\Support\Admin\SystemWords::count(count($dayEvents), 'event', 'events').' on '.$dayWords;
                        @endphp
                        <td @if ($popover !== null) data-mh-popover-host="{{ $popover }}" @endif>
                            @if ($big)
                                <div class="mh-month__box">
                                    <span @class($dayClasses) @if ($day->today) aria-current="date" @endif>{{ $day->date->format('j') }}</span>
                                    @if ($popover !== null)
                                        <x-popover.button class="mh-month__more" :for="$popover" :label="$popoverButton">{{ \App\Support\Admin\SystemWords::number(count($dayEvents)) }}</x-popover.button>
                                    @endif
                                    @foreach ($dayEvents as $event)
                                        <a class="mh-month__event" href="{{ $event->href }}" data-mh-page>{{ $event->title }}</a>
                                    @endforeach
                                    @foreach ($busyByDay[$day->date->format('Y-m-d')] ?? [] as $busy)
                                        <span class="mh-month__event mh-month__event--busy" title="{{ $busy->whenAndWhere() }}" data-testid="calendarMonthBusy">Private event<span class="visually-hidden"> {{ $busy->whenAndWhere() }}</span></span>
                                    @endforeach
                                </div>
                            @elseif ($day->on && $day->inMonth && isset($linked[$day->date->format('Y-m-d')]))
                                <a @class($dayClasses) href="#{{ \App\Support\Calendar\CalendarDay::anchorOf($prefix, $linked[$day->date->format('Y-m-d')]) }}" @if ($day->today) aria-current="date" @endif @if ($popover !== null) data-mh-popover-focus @endif>{{ $day->date->format('j') }}</a>
                            @else
                                <span @class($dayClasses) @if ($day->today) aria-current="date" @endif>{{ $day->date->format('j') }}</span>
                            @endif
                            @if ($popover !== null && ! $big)
                                <x-popover.button class="mh-month__more" :for="$popover" :label="$popoverButton">{{ \App\Support\Admin\SystemWords::number(count($dayEvents)) }}</x-popover.button>
                            @endif
                            @if ($popover !== null)
                                <x-popover class="mh-month__popover" :id="$popover" :label="$dayWords" data-testid="calendarDayPopover">
                                    <p class="mh-popover__title">{{ $dayWords }}</p>
                                    <ul class="mh-popover__list">
                                        @foreach ($dayEvents as $event)
                                            <li><a href="{{ $event->href }}" data-mh-page>{{ $event->title }}</a> <span class="mh-popover__note">{{ $event->when() }}</span></li>
                                        @endforeach
                                    </ul>
                                </x-popover>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    <p class="mh-month__key"><span class="mh-month__key-on">Event</span><span class="mh-month__key-today">Today</span></p>
</div>
