<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\ApiClient\ApiPool;
use App\ApiClient\AreaBusyTime;
use App\ApiClient\AreaBusyTimeList;
use App\ApiClient\CalendarEvent as Answer;
use App\ApiClient\CalendarEventList;
use App\ApiClient\EventCategoryHeading;
use App\ApiClient\EventCategoryHeadingList;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventType;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Enums\CalendarShow;
use App\Enums\CalendarView;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarBusyTime;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarMonth;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarShown;
use App\Support\Calendar\CalendarSpan;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The calendar at the centre of the visitor's home, the member's home and `/events` (docs/design.md
 * EVT-2, EVT-28, POR-8), read from the server for one page. The span of days comes from the address and
 * today in the organization's time zone ({@see CalendarSpan}); everything else comes from the answer.
 *
 * It calls listEventCategories for the chips, the most used first, then listEvents for the span, with each word of the address
 * passed on as a filter: Classes as the type `class`, "No sign-up needed" as registration `none`, Free as
 * `free`, and one category by its id. The list, which is what is coming, asks the server for only what
 * is not over (`coming`); a month and a week show the whole of their days. The list is never filtered,
 * counted or priced here. The client carries the signed-in person's token where there is one, so the
 * events for members and the member's price come from the server alone, and a visitor's call carries none.
 * For a person signed in, Mine is passed on as `mine`, the events they are registered for, and each line
 * takes from the server's `yours` whether they may register and whether they are registered; a visitor's
 * address that names Mine is read without it, so a visitor's calendar is the same with it or without.
 *
 * In every view of a calendar that is not filtered, it also calls listAreaBusyTimes for the
 * same span (EVT-26): the times areas are taken by private events, which the calendar draws as blocks that
 * say "Private event". A private event is no class, not free, of no category, needs no sign-up and is
 * nobody's own, so a chip shows none.
 *
 * The events read are kept for the rest of the page ({@see CalendarPageEvents}), so a card of the same page
 * asks the server nothing it has already answered.
 *
 * When the events cannot be read, the calendar says it cannot be shown now, never that nothing is on.
 * When the categories cannot be read, the calendar is drawn with no category's chip, and a category the
 * address names is dropped, as one the organization does not offer is. When the busy times cannot be
 * read, the calendar is drawn without them.
 *
 * Its reads go in the request's pool ({@see ApiPool}): the categories beside the organization, then, as
 * those answer, the first page of the events with the first of the busy times; a page after the first is
 * read in turn. It is bound for the request, so the calendar a page asked for is the one it draws.
 */
final class CalendarFeed
{
    /** The most events one page of listEvents answers. */
    public const int PAGE = 200;

    /** The most pages read for one span, which two months never come near. */
    public const int MOST_PAGES = 5;

    /** The most categories read for the chips: one page. */
    public const int CATEGORIES = 200;

    /** @var ?PendingCall<EventCategoryHeadingList> The categories asked for; null until they are. */
    private ?PendingCall $categoriesCall = null;

    /** What the address asks, as the calendar reads it; null until the calendar is asked for. */
    private ?CalendarQuery $query = null;

    /** The days asked for; null until the calendar is asked for. */
    private ?CalendarSpan $span = null;

    /** Today in the organization's time zone, as the calendar was asked for. */
    private ?\DateTimeImmutable $today = null;

    /** @var list<array{id: string, name: string}> The categories, as the chips draw them. */
    private array $categories = [];

    /** @var ?PendingCall<CalendarEventList> The first page of the events; null until the calendar is asked for. */
    private ?PendingCall $eventsCall = null;

    /** @var ?PendingCall<AreaBusyTimeList> The first page of the busy times; null where the view draws none. */
    private ?PendingCall $busyCall = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $organization  The organization's time zone.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  The address of an event's own page.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     * @param  SignedInSession  $session  Whether a person is signed in, for whom Mine is a filter.
     * @param  CalendarPageEvents  $read  Where the events read are kept for the rest of the page.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly OrganizationTime $organization,
        private readonly ClockInterface $clock,
        private readonly RefusalsForPeople $refusals,
        private readonly UrlGenerator $urls,
        private readonly LoggerInterface $log,
        private readonly SignedInSession $session,
        private readonly CalendarPageEvents $read,
    ) {}

    /**
     * Ask for the categories in the request's pool, once: what the calendar's own reads need beside the
     * organization's time zone.
     */
    public function askCategories(): void
    {
        $this->categoriesCall();
    }

    /**
     * The categories' call, added to the pool the first time.
     *
     * @return PendingCall<EventCategoryHeadingList>
     */
    private function categoriesCall(): PendingCall
    {
        return $this->categoriesCall ??= $this->pool->listEventCategories(null, self::CATEGORIES);
    }

    /**
     * Ask for the calendar of a page in the request's pool, once: the first page of the events of the span
     * the address asks, and of the busy times where the view draws them. The span needs the organization's
     * time zone and the categories, so it reads them, asking for both first; a page that wants them in a
     * round before asks for them there ({@see OrganizationTime::ask()}, {@see self::askCategories()}).
     *
     * @param  array<array-key, mixed>  $address  The page's query, as the request gives it.
     */
    public function ask(array $address): void
    {
        if ($this->query !== null) {
            return;
        }
        $this->organization->ask();
        $this->askCategories();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
        $query = CalendarQuery::fromQuery($address);
        if (! $this->session->isSignedIn()) {
            $query = $query->without(CalendarShow::Mine);
        }
        $this->categories = $this->categories();
        if ($query->category !== null && ! in_array($query->category, array_column($this->categories, 'id'), true)) {
            $query = $query->withoutCategory();
        }
        $span = CalendarSpan::of($query, $today);
        $this->query = $query;
        $this->span = $span;
        $this->today = $today;
        $this->read->asked($query, $span);
        $this->eventsCall = $this->pool->listEvents(...self::eventsAsked($query, $span, null));
        $this->busyCall = ! $query->isFiltered() ? $this->pool->listAreaBusyTimes($span->fromDay(), $span->untilDay(), null, self::PAGE) : null;
    }

    /**
     * The calendar of a page, as its address asks. It is asked for first where it was not
     * ({@see self::ask()}); a page asks once, for one address.
     *
     * @param  array<array-key, mixed>  $address  The page's query, as the request gives it.
     * @param  string  $page  The page's own address, with no query.
     */
    public function shown(array $address, string $page): CalendarShown
    {
        $this->ask($address);
        $query = $this->query ?? throw new \LogicException('The calendar was not asked for.');
        $span = $this->span ?? throw new \LogicException('The calendar was not asked for.');
        $today = $this->today ?? throw new \LogicException('The calendar was not asked for.');
        $zone = $today->getTimezone();
        $signedIn = $this->session->isSignedIn();
        $categories = $this->categories;
        $answers = $this->events($query, $span);
        $more = $span->after === null ? null : [
            'href' => $query->inMonth($span->after->format(CalendarMonth::ADDRESS))->link($page),
            'label' => 'Show '.$span->after->format('F'),
        ];
        if (! is_array($answers)) {
            return new CalendarShown([], $categories, $answers, $query, $today, $page, null, $signedIn);
        }
        $this->read->keep($answers);
        $lines = [];
        foreach ($answers as $answer) {
            $line = CalendarLines::line($answer, $this->urls->to('/events/'.rawurlencode($answer->id)), $zone, $span, $answer->picture, ! $signedIn);
            if ($line instanceof CalendarEvent) {
                $lines[] = $line;
            }
        }

        $busyTimes = $this->busyCall !== null ? $this->busyTimes($this->busyCall, $span, $zone) : [];

        return new CalendarShown($lines, $categories, null, $query, $today, $page, $more, $signedIn, $busyTimes);
    }

    /**
     * The times areas are taken by private events in the span, every page of them, in the server's order:
     * the first from the call asked, and each after it in turn.
     *
     * @param  PendingCall<AreaBusyTimeList>  $first  The first page's call.
     * @param  CalendarSpan  $span  The days.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which each is drawn.
     * @return list<CalendarBusyTime> None where they cannot be read.
     */
    private function busyTimes(PendingCall $first, CalendarSpan $span, \DateTimeZone $zone): array
    {
        $busyTimes = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            try {
                $answer = $page === 0 ? $first->answer() : $this->pool->listAreaBusyTimes($span->fromDay(), $span->untilDay(), $cursor, self::PAGE)->answer();
            } catch (UnexpectedAnswer $failure) {
                $this->log->warning('The busy times of areas could not be read', ['reason' => $failure->getMessage()]);

                return [];
            }
            if ($answer instanceof Refusal) {
                $this->refusals->forPerson($answer, 'listAreaBusyTimes');
                $this->log->warning('The busy times of areas could not be read', ['reason' => $answer->error->code]);

                return [];
            }
            array_push($busyTimes, ...array_map(static fn (AreaBusyTime $busy): CalendarBusyTime => new CalendarBusyTime($busy->area->name, $busy->startsAt->setTimezone($zone), $busy->endsAt->setTimezone($zone), $busy->day), $answer->items));
            $cursor = $answer->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $busyTimes;
    }

    /**
     * The organization's categories, the most used first: by how many coming events name each, as the
     * server counts them, and by name, as the server orders them, where two are named by as many.
     *
     * @return list<array{id: string, name: string}> None where they cannot be read.
     */
    private function categories(): array
    {
        try {
            $answer = $this->categoriesCall()->answer();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The categories of events could not be read', ['reason' => $failure->getMessage()]);

            return [];
        }
        if ($answer instanceof Refusal) {
            $this->refusals->forPerson($answer, 'listEventCategories');

            return [];
        }

        $categories = $answer->items;
        usort($categories, static fn (EventCategoryHeading $one, EventCategoryHeading $other): int => $other->comingEventCount <=> $one->comingEventCount);

        return array_map(static fn (EventCategoryHeading $category): array => ['id' => $category->id, 'name' => $category->name], $categories);
    }

    /**
     * The events of the span the server answers, every page of them: the first from the call asked, and
     * each after it in turn.
     *
     * @param  CalendarQuery  $query  The filter's words.
     * @param  CalendarSpan  $span  The days.
     * @return list<Answer>|string The events; where they cannot be read, the server's words for why, or
     *                             empty where it gave none.
     */
    private function events(CalendarQuery $query, CalendarSpan $span): array|string
    {
        $events = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            try {
                $answer = $page === 0 && $this->eventsCall !== null ? $this->eventsCall->answer() : $this->pool->listEvents(...self::eventsAsked($query, $span, $cursor))->answer();
            } catch (UnexpectedAnswer $failure) {
                $this->log->warning('The calendar could not be read', ['reason' => $failure->getMessage()]);

                return '';
            }
            if ($answer instanceof Refusal) {
                return $this->refusals->forPerson($answer, 'listEvents')->message;
            }
            array_push($events, ...$answer->items);
            $cursor = $answer->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $events;
    }

    /**
     * What listEvents is asked for a page of the span, by the operation's names for its fields.
     *
     * @param  CalendarQuery  $query  The filter's words.
     * @param  CalendarSpan  $span  The days.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @return array{from: string, until: string, categoryId: ?string, type: ?EventType, free: ?bool, registration: ?EventRegistration, coming: ?bool, mine: ?bool, cursor: ?string, limit: int}
     */
    private static function eventsAsked(CalendarQuery $query, CalendarSpan $span, ?string $cursor): array
    {
        return [
            'from' => $span->fromDay(),
            'until' => $span->untilDay(),
            'categoryId' => $query->category,
            'type' => $query->shows(CalendarShow::Classes) ? EventType::ClassValue : null,
            'free' => $query->shows(CalendarShow::Free) ? true : null,
            'registration' => $query->shows(CalendarShow::NoSignUp) ? EventRegistration::None : null,
            'coming' => $query->view === CalendarView::List ? true : null,
            'mine' => $query->shows(CalendarShow::Mine) ? true : null,
            'cursor' => $cursor,
            'limit' => self::PAGE,
        ];
    }
}
