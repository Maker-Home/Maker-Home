<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent as EventAnswer;
use App\ApiClient\CalendarEventList;
use App\ApiClient\Course;
use App\ApiClient\CourseList;
use App\ApiClient\EventAudience;
use App\ApiClient\EventType;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\Checkout\ChallengePages;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarSpan;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * `GET /classes`: the visitor's Classes page (docs/design.md POR-8, EVT-17, EVT-41), in the public layout,
 * beside the calendar: every course the organization teaches, grouped by category.
 *
 * It reads, in one round, listCourses with no token, every page by its cursor, as the server answers a
 * visitor: the courses for everyone whole and those for members short; and listEvents, the published
 * classes for everyone still to come, as the calendar's list reads it, for the seats of each course's next
 * class. A course is a card ({@see PublicCourseCard}) under every category it names, the groups A to Z by
 * name and "Other classes", the courses that name none, last; the page counts each course once. A course
 * that needs more instructors and has no class coming stands in the fold at the end, "Courses looking for
 * an instructor", with the one button Interested in teaching, which signs the visitor in and comes back to
 * the member's form (EVT-41), and in no group.
 *
 * The address keeps three words ({@see self::VIEW}, {@see self::SEARCH}, {@see self::GROUP}): the view, All
 * classes or Coming up, which keeps the courses whose next class the server names; the words searched for
 * in the name, which the server searches; and the group chosen by its chip, the courses of one category or
 * of none. A chip, a view and the search each redraw the part of the page that holds the groups in place
 * ({@see self::LIST}). The groups and the chips are those of the courses the server answered for the
 * search, so a chip stays while its group has nothing coming, and says so under its heading.
 *
 * A person signed in is sent on to their own Classes page. Where the courses cannot be read the page says
 * so, never that there are none; where the classes alone cannot, the cards say nothing of seats. While
 * public checkout asks a check of the visitor, the page reads it and its policy allows the check's host,
 * as the home does, since an event's page it opens in the dialog draws it ({@see ChallengePages::allowFor()}).
 * Like the home, it may be kept for a minute.
 */
final readonly class ShowClasses
{
    /** The page's title, and the menu's entry. */
    public const string TITLE = 'Classes';

    /** The part a chip, a view, the search and a course's page opened over it redraw. */
    public const string LIST = 'publicClasses';

    /** The word of the address that names the view. */
    public const string VIEW = 'view';

    /** The view of the courses with a class coming. */
    public const string COMING = 'coming';

    /** The word of the address that holds the words searched for. */
    public const string SEARCH = 'search';

    /** The word of the address that names the group chosen: a category's id, or {@see self::OTHER}. */
    public const string GROUP = 'group';

    /** The group of the courses that name no category. */
    public const string OTHER = 'other';

    /** The heading of the courses that name no category. */
    public const string OTHER_NAME = 'Other classes';

    /** The fewest letters the server searches for. */
    private const int FEWEST_LETTERS = 2;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  OrganizationTime  $organization  The organization's name, time zone and whether a check is asked.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
        private LoggerInterface $log,
    ) {}

    /**
     * The page, or the person's own Classes page for a person signed in.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($this->urls->route('portal.classes'), 303);
        }
        if (ChallengePages::asked($this->organization->organization())) {
            ChallengePages::allowFor($request, $this->pool->readCheckoutState()->answer());
        }
        $coming = $request->query(self::VIEW) === self::COMING;
        $typed = $request->query(self::SEARCH);
        $search = is_string($typed) ? trim($typed) : '';
        $sent = mb_strlen($search) >= self::FEWEST_LETTERS ? $search : null;
        $chosen = $request->query(self::GROUP);
        $group = is_string($chosen) && $chosen !== '' ? $chosen : null;
        $firstCourses = $this->pool->listCourses(search: $sent, limit: CalendarFeed::PAGE);
        $firstClasses = $this->pool->listEvents(state: 'published', audience: EventAudience::Everyone, type: EventType::ClassValue, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $courses = $this->courses($firstCourses, $sent);
        $classes = $this->classes($firstClasses);
        $cards = is_array($courses) ? $this->cards($courses, is_array($classes) ? $classes : []) : [];
        $groups = self::groups(array_values(array_filter($cards, static fn (PublicCourseCard $card): bool => ! self::inFold($card))));
        $page = $this->urls->route('public.classes');
        $kept = [self::VIEW => $coming ? self::COMING : null, self::SEARCH => $search];
        $shown = static fn (PublicCourseCard $card): bool => ! $coming || $card->scheduled();

        return new Response($this->views->make('public.classes.index', [
            'organizationName' => $this->organization->name(),
            'unavailable' => is_array($courses) ? null : $courses,
            'count' => count(array_filter($cards, $shown)),
            'groups' => array_map(static fn (array $one): array => [...$one, 'cards' => array_values(array_filter($one['cards'], $shown))],
                $group === null ? $groups : array_values(array_filter($groups, static fn (array $one): bool => $one['id'] === $group))),
            'chosen' => $group,
            'coming' => $coming,
            'search' => $search,
            'chips' => [
                ['label' => 'All', 'href' => self::address($page, $kept), 'current' => $group === null],
                ...array_map(static fn (array $one): array => ['label' => $one['name'], 'href' => self::address($page, [...$kept, self::GROUP => $one['id']]), 'current' => $one['id'] === $group], $groups),
            ],
            'views' => [
                ['label' => 'All classes', 'href' => self::address($page, [self::SEARCH => $search, self::GROUP => $group]), 'current' => ! $coming],
                ['label' => 'Coming up', 'href' => self::address($page, [self::VIEW => self::COMING, self::SEARCH => $search, self::GROUP => $group]), 'current' => $coming],
            ],
            'page' => $page,
            // The fold stands under every group, and under none chosen alone or in the view of what is coming.
            'fold' => $group === null && ! $coming ? array_values(array_filter($cards, self::inFold(...))) : [],
            'teach' => $this->urls->route('signIn.start', ['returnTo' => $this->urls->route('portal.teaching.applications.new', [], false)]),
            'signInReturnTo' => $this->urls->route('portal.classes', [], false),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * The page's address with the words of its query that are set.
     *
     * @param  string  $page  The page's address.
     * @param  array<string, ?string>  $words  Each word of the query, null or empty where it is not set.
     */
    private static function address(string $page, array $words): string
    {
        $query = http_build_query(array_filter($words, static fn (?string $value): bool => $value !== null && $value !== ''));

        return $query === '' ? $page : $page.'?'.$query;
    }

    /**
     * Whether a card stands in the fold of the courses looking for an instructor: it needs more instructors
     * and has no class coming (EVT-41).
     *
     * @param  PublicCourseCard  $card  The card.
     */
    private static function inFold(PublicCourseCard $card): bool
    {
        return $card->needsInstructors && ! $card->scheduled();
    }

    /**
     * The groups: one for each category a card names, A to Z by its name, each with every card that names it,
     * then the cards that name none, as "Other classes".
     *
     * @param  list<PublicCourseCard>  $cards  The cards, in the server's order.
     * @return list<array{id: string, name: string, cards: list<PublicCourseCard>}>
     */
    private static function groups(array $cards): array
    {
        $groups = [];
        $other = [];
        foreach ($cards as $card) {
            if ($card->categories === []) {
                $other[] = $card;
            }
            foreach ($card->categories as $category) {
                $groups[$category['id']] ??= ['id' => $category['id'], 'name' => $category['name'], 'cards' => []];
                $groups[$category['id']]['cards'][] = $card;
            }
        }
        $groups = array_values($groups);
        usort($groups, static fn (array $one, array $two): int => [mb_strtolower($one['name']), $one['id']] <=> [mb_strtolower($two['name']), $two['id']]);

        return $other === [] ? $groups : [...$groups, ['id' => self::OTHER, 'name' => self::OTHER_NAME, 'cards' => $other]];
    }

    /**
     * The cards, one for each course, in the server's order: a course answered whole leads to its own page,
     * opened over this one, and one for members to signing in, which comes back to the member's page of it.
     *
     * @param  list<Course>  $courses  The courses, as listCourses answers them to a visitor.
     * @param  list<EventAnswer>  $classes  The classes for everyone still to come.
     * @return list<PublicCourseCard>
     */
    private function cards(array $courses, array $classes): array
    {
        $zone = $this->organization->zone();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $span = CalendarSpan::of(CalendarQuery::fromQuery([]), $today);
        $byId = [];
        foreach ($classes as $class) {
            $byId[$class->id] = $class;
        }
        $cards = [];
        foreach ($courses as $course) {
            $next = $course->nextClass === null ? null : ($byId[$course->nextClass->id] ?? null);
            $line = $next === null ? null : CalendarLines::line($next, $this->urls->to('/events/'.rawurlencode($next->id)), $zone, $span);
            $href = $course->whole
                ? $this->urls->route('public.classes.course', ['courseId' => $course->id])
                : $this->urls->route('signIn.start', ['returnTo' => $this->urls->route('portal.classes.course', ['courseId' => $course->id], false)]);
            $cards[] = PublicCourseCard::of($course, $href, $line instanceof CalendarEvent ? $line : null);
        }

        return $cards;
    }

    /**
     * Every course the server answers a visitor for the search, every page by its cursor.
     *
     * @param  PendingCall<CourseList>  $first  The first page, sent with the round.
     * @param  ?string  $search  The words searched for; null for none.
     * @return list<Course>|string The courses; where they cannot be read, the server's words for why, or
     *                             empty where it gave none.
     */
    private function courses(PendingCall $first, ?string $search): array|string
    {
        $items = [];
        $call = $first;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            $answer = $this->answerOf($call, 'listCourses');
            if (! $answer instanceof CourseList) {
                return $answer;
            }
            array_push($items, ...$answer->items);
            if ($answer->nextCursor === null) {
                break;
            }
            $call = $this->pool->listCourses(search: $search, cursor: $answer->nextCursor, limit: CalendarFeed::PAGE);
        }

        return $items;
    }

    /**
     * Every published class for everyone still to come, every page by its cursor.
     *
     * @param  PendingCall<CalendarEventList>  $first  The first page, sent with the round.
     * @return list<EventAnswer>|string The classes; where they cannot be read, the server's words for why.
     */
    private function classes(PendingCall $first): array|string
    {
        $items = [];
        $call = $first;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            $answer = $this->answerOf($call, 'listEvents');
            if (! $answer instanceof CalendarEventList) {
                return $answer;
            }
            array_push($items, ...$answer->items);
            if ($answer->nextCursor === null) {
                break;
            }
            $call = $this->pool->listEvents(state: 'published', audience: EventAudience::Everyone, type: EventType::ClassValue, coming: true, cursor: $answer->nextCursor, limit: CalendarFeed::PAGE);
        }

        return $items;
    }

    /**
     * One page's answer, or the words for why it cannot be read.
     *
     * @template TList of object
     *
     * @param  PendingCall<TList>  $call  The page's call.
     * @param  string  $operation  Its operation, for the words of a refusal.
     * @return TList|string The page; the server's words where it refused, or empty where it could not be read.
     */
    private function answerOf(PendingCall $call, string $operation): object|string
    {
        try {
            $answer = $call->answer();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('A list of the Classes page could not be read', ['operation' => $operation, 'reason' => $failure->getMessage()]);

            return '';
        }

        return $answer instanceof Refusal ? $this->refusals->forPerson($answer, $operation)->message : $answer;
    }
}
