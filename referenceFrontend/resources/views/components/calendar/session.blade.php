{{--
    One line of the calendar (App\Support\Calendar\CalendarSession), drawn as the approved sketch's card. On
    the left: its marks (the first, which says how it stands, then up to two more categories and a move
    or a canceling), its title, when and where, and what it asks in the server's words. On the right,
    past a rule: the price, the other price small under it, how the seats stand with a dot, and its one
    button. The whole card is one link to the session's own page, a page of its own (`data-mh-page`); the
    button is drawn as a button and is part of the link, so the card has one place to press. A session the
    person is registered for says so.
    `picture`, given by the List view, draws the session's picture small before its facts where it has one,
    with no words of its own, since the title beside it names the session.
--}}
@props(['session', 'picture' => false])
@php
    $shownPicture = $picture ? $session->picture : null;
@endphp
<a {{ $attributes->class(['mh-session', 'mh-session--mine' => $session->mine, 'mh-session--picture' => $shownPicture !== null]) }} href="{{ $session->href }}" data-mh-page>
    @if ($shownPicture !== null)
        <x-picture class="mh-session__picture" :picture="$shownPicture" :public="$session->publicPicture" lazy testid="calendarEventPicture" />
    @endif
    <span class="mh-session__body">
        <span class="mh-session__head">
            <span class="{{ $session->typeTone->classes() }}">{{ $session->type }}</span>
            @foreach ($session->marks as $mark)
                <span class="{{ $mark->tone->classes() }}">{{ $mark->words }}</span>
            @endforeach
            @if ($session->mine)
                <span class="{{ \App\Enums\CalendarTone::Open->classes() }}">You are registered</span>
            @endif
        </span>
        <span class="mh-session__title">{{ $session->title }}</span>
        <span class="mh-session__meta">{{ $session->whenAndWhere() }}</span>
        @if ($session->asks !== [] || $session->lacks !== [])
            <span class="mh-session__tags">
                @foreach ($session->asks as $ask)
                    <span class="{{ \App\Enums\CalendarTone::Plain->classes() }}">{{ $ask }}</span>
                @endforeach
                @foreach ($session->lacks as $lack)
                    <span class="{{ \App\Enums\CalendarTone::Lacking->classes() }}">{{ $lack }}</span>
                @endforeach
            </span>
        @endif
    </span>
    <span class="mh-session__side">
        <span class="mh-session__price">
            @if ($session->price !== null)
                <span class="mh-price">{{ $session->price }}</span>
            @endif
            @if ($session->otherPrice !== null)
                <span class="mh-price__other">{{ $session->otherPrice }}</span>
            @endif
            @if ($session->seatsWords !== null)
                <span class="{{ $session->seats->classes() }}">{{ $session->seatsWords }}</span>
            @endif
        </span>
        <span @class(['btn', 'btn-sm', 'btn-primary' => $session->actionLeads, 'btn-outline-secondary' => ! $session->actionLeads])>{{ $session->action }}</span>
    </span>
</a>
