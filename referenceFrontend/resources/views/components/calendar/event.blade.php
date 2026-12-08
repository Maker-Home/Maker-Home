{{--
    One line of the calendar (App\Support\Calendar\CalendarEvent), drawn as the approved sketch's card. On
    the left: its marks (the first, which says how it stands, then up to two more categories and a move
    or a canceling), its title, when and where, and what it asks in the server's words. On the right,
    past a rule: the price, the other price small under it, how the seats stand with a dot, and its one
    button. The whole card is one link to the event's own page, a page of its own (`data-mh-page`); the
    button is drawn as a button and is part of the link, so the card has one place to press. An event the
    person is registered for says so.
    `picture`, given by the List view, draws the event's picture small before its facts where it has one,
    with no words of its own, since the title beside it names the event.
--}}
@props(['event', 'picture' => false])
@php
    $shownPicture = $picture ? $event->picture : null;
@endphp
<a {{ $attributes->class(['mh-event', 'mh-event--mine' => $event->mine, 'mh-event--picture' => $shownPicture !== null]) }} href="{{ $event->href }}" data-mh-page>
    @if ($shownPicture !== null)
        <x-picture class="mh-event__picture" :picture="$shownPicture" :public="$event->publicPicture" lazy testid="calendarEventPicture" />
    @endif
    <span class="mh-event__body">
        <span class="mh-event__head">
            <span class="{{ $event->typeTone->classes() }}">{{ $event->type }}</span>
            @foreach ($event->marks as $mark)
                <span class="{{ $mark->tone->classes() }}">{{ $mark->words }}</span>
            @endforeach
            @if ($event->mine)
                <span class="{{ \App\Enums\CalendarTone::Open->classes() }}">You are registered</span>
            @endif
        </span>
        <span class="mh-event__title">{{ $event->title }}</span>
        <span class="mh-event__meta">{{ $event->whenAndWhere() }}</span>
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
            @if ($event->price !== null)
                <span class="mh-price">{{ $event->price }}</span>
            @endif
            @if ($event->otherPrice !== null)
                <span class="mh-price__other">{{ $event->otherPrice }}</span>
            @endif
            @if ($event->seatsWords !== null)
                <span class="{{ $event->seats->classes() }}">{{ $event->seatsWords }}</span>
            @endif
        </span>
        <span @class(['btn', 'btn-sm', 'btn-primary' => $event->actionLeads, 'btn-outline-secondary' => ! $event->actionLeads])>{{ $event->action }}</span>
    </span>
</a>
