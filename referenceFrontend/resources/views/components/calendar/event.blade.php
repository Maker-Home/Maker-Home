{{--
    One line of the calendar: the event's kind, its title, when and where, what it asks, the seats left,
    the price, and its one button, all one link to the event (App\Support\Calendar\CalendarEvent). The
    button is drawn as a button and is part of the link, so the line has one place to press. An event
    the person is registered for says so.
--}}
@props(['event'])
<a {{ $attributes->class(['mh-event', 'mh-event--mine' => $event->mine]) }} href="{{ $event->href }}">
    <span class="mh-event__body">
        <span class="mh-event__head">
            <span class="{{ $event->kindTone->classes() }}">{{ $event->kind }}</span>
            @if ($event->mine)
                <span class="{{ \App\Enums\CalendarTone::Open->classes() }}">You are registered</span>
            @endif
        </span>
        <span class="mh-event__title">{{ $event->title }}</span>
        <span class="mh-event__meta">{{ $event->when() }} · {{ $event->place }}</span>
        @if ($event->asks !== [] || $event->lacks !== [])
            <span class="mh-event__tags">
                @foreach ($event->asks as $ask)
                    <span class="{{ \App\Enums\CalendarTone::Plain->classes() }}">{{ $ask }}</span>
                @endforeach
                @foreach ($event->lacks as $lack)
                    <span class="{{ \App\Enums\CalendarTone::Lacking->classes() }}">{{ $lack }}</span>
                @endforeach
            </span>
        @endif
    </span>
    <span class="mh-event__side">
        <span class="mh-event__price">
            <span class="mh-price">{{ $event->price }}</span>
            @if ($event->otherPrice !== null)
                <span class="mh-price__other">{{ $event->otherPrice }}</span>
            @endif
            <span class="{{ $event->seats->classes() }}">{{ $event->seatsWords }}</span>
        </span>
        <span @class(['btn', 'btn-sm', 'btn-primary' => $event->actionLeads, 'btn-outline-secondary' => ! $event->actionLeads])>{{ $event->action }}</span>
    </span>
</a>
