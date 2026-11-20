{{--
    A time an area is taken by a private event (App\Support\Calendar\CalendarBusyTime, docs/design.md
    EVT-26), drawn in the list of the week and of the month on a phone in the look of a line of the list
    (<x-calendar.event>), muted: the words "Private event" and under them when and where. It has no mark,
    no price, no button and no picture, and it is no link: it opens nothing, since nothing of the event is
    given but its area and its times.
--}}
@props(['busy'])
<div {{ $attributes->class(['mh-event', 'mh-event--busy']) }} data-testid="calendarBusy">
    <span class="mh-event__body">
        <span class="mh-event__title">Private event</span>
        <span class="mh-event__meta">{{ $busy->whenAndWhere() }}</span>
    </span>
</div>
