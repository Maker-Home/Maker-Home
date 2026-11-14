{{--
    The calendar (docs/design.md section 5.1, EVT-2): the centre of the visitor's home and the member's,
    and the whole of the events page. One component draws all three.

    On a wide screen, the coming weeks as a list, with the month beside it; on a phone, a list by day,
    and no month. Above the list, chips that filter it by adding or dropping a word of the address
    (App\Support\Calendar\CalendarQuery); `member` adds the chips only a signed-in member has. `views`
    offers List, Month and Week as three links, for the events page; elsewhere the calendar is the list.
    The month's arrows are links too, so all of it works with script off.

    `events` are the lines to draw (App\Support\Calendar\CalendarEvent), as an operation answers them,
    in the organization's time zone; none is ever made up. No operation answers events yet, so every page
    draws the calendar with none, and it says "Nothing is on the calendar yet." With a filter on and
    nothing matching, it says "Nothing matches." and offers "Show everything".

    The cards that stand beside the calendar are slots: `first` stands above the calendar on a phone and
    at the top of the side column on a wide screen (a member's membership, what is left to finish); the
    slot stands below the calendar on a phone and under the month on a wide screen.

    `today` is now in the organization's time zone, and `query` and `page` what the address asks and the
    page's own address with no query; each is read from the request and the clock where not given. `id`
    makes the calendar's ids and labels its own, for a page that draws two.
--}}
@props(['events' => [], 'title' => 'Coming up', 'id' => 'calendar', 'views' => false, 'member' => false, 'today' => null, 'query' => null, 'page' => null, 'first' => null, 'testid' => 'calendar'])
@inject('clock', 'Psr\Clock\ClockInterface')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $today ??= \DateTimeImmutable::createFromInterface($clock->now())->setTimezone($organization->zone());
    $query ??= \App\Support\Calendar\CalendarQuery::fromQuery(request()->query());
    $page ??= request()->url();
    $shown = array_values(array_filter($events, static fn (\App\Support\Calendar\CalendarEvent $event): bool => $query->matches($event)));
    $view = $views ? $query->view : \App\Enums\CalendarView::List;
    $month = \App\Support\Calendar\CalendarMonth::fromAddress($query->month, $today, array_values(array_unique(array_map(static fn (\App\Support\Calendar\CalendarEvent $event): string => $event->day(), $shown))));
    $chips = [['label' => 'Everything', 'href' => $query->everything()->link($page), 'current' => ! $query->isFiltered()]];
    foreach (\App\Enums\CalendarShow::cases() as $word) {
        if ($member || ! $word->forMembersOnly()) {
            $chips[] = ['label' => $word->label(), 'href' => $query->toggled($word)->link($page), 'current' => $query->shows($word)];
        }
    }
    $hasFirst = $first !== null && trim((string) $first) !== '';
    $hasRest = trim((string) $slot) !== '';
@endphp
<section {{ $attributes->class(['mh-calendar', 'mh-calendar--'.$view->value]) }} aria-labelledby="{{ $id }}Title" data-testid="{{ $testid }}">
    @if ($hasFirst)
        <div class="mh-calendar__first">{{ $first }}</div>
    @endif
    <div class="mh-calendar__main">
        <div class="mh-calendar__title">
            <h2 id="{{ $id }}Title">{{ $title }}</h2>
            @if ($views)
                <nav class="mh-views" aria-label="How {{ $title }} is shown">
                    @foreach (\App\Enums\CalendarView::cases() as $option)
                        <a href="{{ $query->inView($option)->link($page) }}" @if ($option === $view) aria-current="true" @endif>{{ $option->label() }}</a>
                    @endforeach
                </nav>
            @endif
        </div>
        <x-chips class="mh-calendar__chips" label="Show in {{ $title }}" :chips="$chips" />

        @if ($view === \App\Enums\CalendarView::Month)
            <x-calendar.month :month="$month" :id="$id.'Month'" :events="$shown" big
                :previous-href="$query->inMonth($month->previous())->link($page)" :next-href="$query->inMonth($month->next())->link($page)" />
        @endif

        @if ($shown === [])
            @if ($query->isFiltered())
                <x-empty icon="calendar-event" testid="calendarEmpty">
                    Nothing matches.
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ $query->everything()->link($page) }}">Show everything</a></x-slot:action>
                </x-empty>
            @else
                <x-empty icon="calendar-event" testid="calendarEmpty">Nothing is on the calendar yet.</x-empty>
            @endif
        @elseif ($view === \App\Enums\CalendarView::Week)
            <x-calendar.list :events="$shown" :prefix="$id" :days="$month->currentWeek()" />
        @else
            <x-calendar.list :class="$view === \App\Enums\CalendarView::Month ? 'mh-calendar__phone-only' : ''" :events="$shown" :prefix="$id" />
        @endif
    </div>
    @if ($view !== \App\Enums\CalendarView::Month)
        <div class="mh-calendar__month">
            <x-calendar.month :month="$month" :id="$id.'Month'" :prefix="$id"
                :previous-href="$query->inMonth($month->previous())->link($page)" :next-href="$query->inMonth($month->next())->link($page)" />
        </div>
    @endif
    @if ($hasRest)
        <div class="mh-calendar__rest">{{ $slot }}</div>
    @endif
</section>
