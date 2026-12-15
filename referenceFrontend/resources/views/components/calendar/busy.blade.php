{{--
    A time an area is taken by a private session (App\Support\Calendar\CalendarBusyTime, docs/design.md
    EVT-26), drawn in the list of the week and of the month on a phone in the look of a line of the list
    (<x-calendar.session>), muted: the words "Private event" and under them when and where. It has no mark,
    no price, no button and no picture, and it is no link: it opens nothing, since nothing of the session is
    given but its area and its times.
--}}
@props(['busy'])
<div {{ $attributes->class(['mh-session', 'mh-session--busy']) }} data-testid="calendarBusy">
    <span class="mh-session__body">
        <span class="mh-session__title">Private event</span>
        <span class="mh-session__meta">{{ $busy->whenAndWhere() }}</span>
    </span>
</div>
