{{--
    The calendar (docs/design.md section 5.1, EVT-2): the centre of the visitor's home and the member's,
    and the whole of the events page. One component draws all three.

    On a wide screen, the coming weeks as a list, with the month beside it; on a phone, a list by day,
    and no month. Above the list, chips that filter it by adding or dropping a word of the address
    (App\Support\Calendar\CalendarQuery): Everything, Classes, one for each of the organization's
    categories, "No sign-up needed", Free and, for a person signed in (`signedIn`), Mine, the events they
    are registered for. `views` offers List, Month and Week as three links. The
    month's arrows are links too, so all of it works with script off.

    `feed` is what App\Services\Calendar\CalendarFeed read for the page (App\Support\Calendar\CalendarShown):
    the lines as the server answered them for the address, already filtered by the server, the
    categories, and the link to the month after the list. Nothing here filters, counts or prices. Where it
    is given, it stands for `events`, `categories`, `unavailable`, `more`, `today`, `query` and `page`,
    which the component page passes one by one, and for `busyTimes`, the times areas are taken by private
    events (EVT-26), which the Month and the Week draw as blocks that say "Private event" and the list of
    what is coming never draws. Where the server could not be read (`unavailable` is not
    null), the calendar says it cannot be shown now, with the server's words where it gave some, and never
    that nothing is on. With neither an event nor a block on, it says "Nothing is on the calendar yet."; with a filter on and
    nothing matching, "No results." and "Show everything".

    The month marks each day on which a line has a meeting. The line under the list, `more`, leads on
    to the month after the last one listed.

    The cards that stand beside the calendar are slots: `first` stands above the calendar on a phone and
    at the top of the side column on a wide screen (a member's membership, what is left to finish); the
    slot stands below the calendar on a phone and under the month on a wide screen.

    Given a `feed`, as a page's one calendar is, its list and its small month are parts of the page
    (public/assets/parts.js, App\Support\Calendar\CalendarShown::MAIN and MONTH), the month drawn empty and
    hidden in the Month view so it is always there to redraw; each line then names them, so the event's
    panel it opens redraws the calendar's marks when it closes after a press in it. `target` names the
    parts a line names in their place, where the page has more to redraw (the event's own page, whose
    panel stands above it: App\Http\Controllers\Public\Events\ShowEvent::CALENDAR_YOURS).

    Given a `feed`, the whole calendar is a part of its page too (CalendarShown::WHOLE), and its own links,
    the chips, the views, the months' arrows, the month after the list and Show everything, redraw it in
    place, with the address and the history following (public/assets/parts.js). Without one they are
    plain links.

    `today` is now in the organization's time zone, and `query` and `page` what the address asks and the
    page's own address with no query; each is read from the request and the clock where not given. `id`
    makes the calendar's ids and labels its own, for a page that draws two.

    `feedLine`, set by the visitor's home alone, draws the line "Add to your calendar" under the list, after
    the line to the next month, in every view (public.calendarFeedLine): a link to the public calendar feed
    at the address the organization's read gives (App\Support\Calendar\CalendarFeedLine), with the category
    chosen on the calendar. It is inside the whole calendar, so a press that redraws it in place carries the
    category it now shows. Where the organization's read did not answer, the line is not drawn.
--}}
@props(['target' => null, 'feed' => null, 'events' => [], 'categories' => [], 'unavailable' => null, 'more' => null, 'title' => 'Upcoming', 'id' => 'calendar', 'views' => false, 'today' => null, 'query' => null, 'page' => null, 'first' => null, 'testid' => 'calendar', 'signedIn' => false, 'feedLine' => false, 'busyTimes' => []])
@inject('clock', 'Psr\Clock\ClockInterface')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    if ($feed instanceof \App\Support\Calendar\CalendarShown) {
        $events = $feed->events;
        $categories = $feed->categories;
        $unavailable = $feed->unavailable;
        $more = $feed->more;
        $today = $feed->today;
        $query = $feed->query;
        $page = $feed->page;
        $signedIn = $feed->signedIn;
        $busyTimes = $feed->busyTimes;
    }
    $today ??= \DateTimeImmutable::createFromInterface($clock->now())->setTimezone($organization->zone());
    $query ??= \App\Support\Calendar\CalendarQuery::fromQuery(request()->query());
    $page ??= request()->url();
    $view = $views ? $query->view : \App\Enums\CalendarView::List;
    $busyTimes = $view === \App\Enums\CalendarView::List ? [] : $busyTimes;
    $daysOn = [];
    foreach ($events as $event) {
        foreach ($event->days as $day) {
            $daysOn[$day] = $day;
        }
    }
    $month = \App\Support\Calendar\CalendarMonth::fromAddress($query->month, $today, array_values($daysOn));
    $wordChip = static fn (\App\Enums\CalendarShow $word): array => ['label' => $word->label(), 'href' => $query->toggled($word)->link($page), 'current' => $query->shows($word)];
    $words = array_values(array_filter(\App\Enums\CalendarShow::cases(), static fn (\App\Enums\CalendarShow $word): bool => $signedIn || $word !== \App\Enums\CalendarShow::Mine));
    $chips = [
        ['label' => 'Everything', 'href' => $query->everything()->link($page), 'current' => ! $query->isFiltered()],
        ...array_map($wordChip, array_values(array_filter($words, static fn (\App\Enums\CalendarShow $word): bool => $word->beforeCategories()))),
        ...array_map(static fn (array $category): array => ['label' => $category['name'], 'href' => $query->toggledCategory($category['id'])->link($page), 'current' => $query->category === $category['id']], $categories),
        ...array_map($wordChip, array_values(array_filter($words, static fn (\App\Enums\CalendarShow $word): bool => ! $word->beforeCategories()))),
    ];
    $part = $feed instanceof \App\Support\Calendar\CalendarShown;
    $target = $part ? ($target ?? \App\Support\Calendar\CalendarShown::PARTS) : null;
    $hasFirst = $first !== null && trim((string) $first) !== '';
    $hasRest = trim((string) $slot) !== '';
    $feedAddress = $feedLine ? $organization->organization()?->calendarFeedAddress : null;
@endphp
<section {{ $attributes->class(['mh-calendar', 'mh-calendar--'.$view->value]) }} aria-labelledby="{{ $id }}Title" data-testid="{{ $testid }}"@if ($part) id="{{ \App\Support\Calendar\CalendarShown::WHOLE }}" data-mh-part @endif>
    @if ($hasFirst)
        <div class="mh-calendar__first">{{ $first }}</div>
    @endif
    <div class="mh-calendar__main"@if ($part) id="{{ \App\Support\Calendar\CalendarShown::MAIN }}" data-mh-part @endif>
        <div class="mh-calendar__title">
            <h2 id="{{ $id }}Title">{{ $title }}</h2>
            @if ($views)
                <nav class="mh-views" aria-label="How {{ $title }} is shown">
                    @foreach (\App\Enums\CalendarView::cases() as $option)
                        <a href="{{ $query->inView($option)->link($page) }}" data-mh-target="{{ \App\Support\Calendar\CalendarShown::WHOLE }}" @if ($option === $view) aria-current="true" @endif>{{ $option->label() }}</a>
                    @endforeach
                </nav>
            @endif
        </div>
        <x-chips class="mh-calendar__chips" label="Show in {{ $title }}" :chips="$chips" :target="\App\Support\Calendar\CalendarShown::WHOLE" />

        @if ($unavailable !== null)
            <x-empty icon="calendar-event" testid="calendarUnavailable">
                The calendar cannot be shown now. {{ $unavailable !== '' ? $unavailable : 'Try again in a minute.' }}
            </x-empty>
        @else
            @if ($view === \App\Enums\CalendarView::Month)
                <x-calendar.month :month="$month" :id="$id.'Month'" :events="$events" :busy-times="$busyTimes" big :target="$target" :step-target="\App\Support\Calendar\CalendarShown::WHOLE"
                    :previous-href="$query->inMonth($month->previous())->link($page)" :next-href="$query->inMonth($month->next())->link($page)" />
            @endif

            @if ($events === [] && $busyTimes === [])
                @if ($query->isFiltered())
                    <x-empty icon="calendar-event" testid="calendarEmpty">
                        No results.
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ $query->everything()->link($page) }}" data-mh-target="{{ \App\Support\Calendar\CalendarShown::WHOLE }}">Show everything</a></x-slot:action>
                    </x-empty>
                @else
                    <x-empty icon="calendar-event" testid="calendarEmpty">Nothing is on the calendar yet.</x-empty>
                @endif
            @elseif ($view === \App\Enums\CalendarView::Week)
                <x-calendar.list :events="$events" :busy-times="$busyTimes" :prefix="$id" :days="$month->currentWeek()" :target="$target" />
            @else
                <x-calendar.list :class="$view === \App\Enums\CalendarView::Month ? 'mh-calendar__phone-only' : ''" :events="$events" :busy-times="$busyTimes" :prefix="$id" :target="$target" :pictures="$view === \App\Enums\CalendarView::List" />
            @endif
            @if ($view === \App\Enums\CalendarView::List && $more !== null)
                <p class="mh-calendar__more" data-testid="{{ $testid }}More"><a href="{{ $more['href'] }}" data-mh-target="{{ \App\Support\Calendar\CalendarShown::WHOLE }}">{{ $more['label'] }}</a></p>
            @endif
        @endif
        @if ($feedAddress !== null)
            @include('public.calendarFeedLine', ['href' => \App\Support\Calendar\CalendarFeedLine::href($feedAddress, $query)])
        @endif
    </div>
    @if ($view !== \App\Enums\CalendarView::Month || $part)
        <div class="mh-calendar__month"@if ($part) id="{{ \App\Support\Calendar\CalendarShown::MONTH }}" data-mh-part @if ($view === \App\Enums\CalendarView::Month) hidden @endif @endif>
            @if ($view !== \App\Enums\CalendarView::Month)
                <x-calendar.month :month="$month" :id="$id.'Month'" :prefix="$id" :step-target="\App\Support\Calendar\CalendarShown::WHOLE" :linked="array_map(static fn (\App\Support\Calendar\CalendarEvent $event): string => $event->day(), $events)"
                    :previous-href="$query->inMonth($month->previous())->link($page)" :next-href="$query->inMonth($month->next())->link($page)" />
            @endif
        </div>
    @endif
    @if ($hasRest)
        <div class="mh-calendar__rest">{{ $slot }}</div>
    @endif
</section>
