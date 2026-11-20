{{--
    The calendar's list: a heading for each day, and that day's events under it, each one line
    (<x-calendar.event>). `events` are in the order they start. `busyTimes`, the times areas are taken by
    private events (<x-calendar.busy>), are drawn among a day's lines in the order of their start; none by
    default. `days`, for the week, are the days to draw whether or not anything is on, and a day with
    nothing says so. Each day's heading has the id the
    month's day links to (App\Support\Calendar\CalendarDay::anchorOf()), made with the calendar's `prefix`.
    `target` is what each line names, where the calendar is a part of its page; null for none. `pictures`
    draws each event's picture small beside its line, as the List view does; the week and the month's list
    on a phone draw none.
--}}
@props(['events', 'busyTimes' => [], 'prefix' => 'calendar', 'days' => null, 'target' => null, 'pictures' => false])
@php
    $byDay = [];
    foreach ([...$events, ...$busyTimes] as $line) {
        $byDay[$line->day()][] = $line;
    }
    if ($busyTimes !== []) {
        foreach ($byDay as $key => $dayLines) {
            usort($dayLines, static fn (object $one, object $other): int => $one->starts <=> $other->starts);
            $byDay[$key] = $dayLines;
        }
        ksort($byDay);
    }
    $dates = [];
    if ($days !== null) {
        foreach ($days as $day) {
            $dates[$day->date->format('Y-m-d')] = $day->date;
        }
    } else {
        foreach ($byDay as $key => $dayEvents) {
            $dates[$key] = $dayEvents[0]->starts;
        }
    }
@endphp
<div {{ $attributes->class(['mh-calendar__list']) }}>
    @foreach ($dates as $key => $date)
        <div class="mh-day" id="{{ \App\Support\Calendar\CalendarDay::anchorOf($prefix, $key) }}">
            <h3 class="mh-day__date">
                <span class="mh-day__week">{{ $date->format('D') }}</span>
                <span class="mh-day__number">{{ $date->format('j') }}</span>
                <span class="mh-day__month">{{ $date->format('F') }}</span>
            </h3>
            <div class="mh-day__events">
                @forelse ($byDay[$key] ?? [] as $line)
                    @if ($line instanceof \App\Support\Calendar\CalendarBusyTime)
                        <x-calendar.busy :busy="$line" />
                    @else
                        <x-calendar.event :event="$line" :target="$target" :picture="$pictures" />
                    @endif
                @empty
                    <p class="mh-day__nothing">Nothing on.</p>
                @endforelse
            </div>
        </div>
    @endforeach
</div>
