<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent as Answer;
use App\ApiClient\EventAudience;
use App\ApiClient\EventType;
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
 * `GET /classes`: the visitor's Classes page (docs/design.md POR-8, EVT-2), in the public layout, beside
 * the calendar. It reads listEvents once with no token, as the calendar's list reads it, every page by
 * its cursor: the published classes for everyone that are still to come. They are grouped by course, the
 * course of the soonest class first, each a card ({@see PublicCourseCard}) whose classes each open their
 * event's page as a line of the calendar does. Nothing about teaching or asking for a class is read or
 * drawn. A person signed in is sent on to their own Classes page. Where the classes cannot be read the
 * page says so, never that there are none. While public checkout asks a check of the visitor, the page
 * reads it and its policy allows the check's host, as the home does, since an event's page it opens in
 * the dialog draws it ({@see ChallengePages::allowFor()}). Like the home, it may be kept for a minute.
 */
final readonly class ShowClasses
{
    /** The page's title, and the menu's entry. */
    public const string TITLE = 'Classes';

    /** The part a class's page, opened over this one, redraws when it closes. */
    public const string LIST = 'publicClasses';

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
        $answers = $this->classes();

        return new Response($this->views->make('public.classes.index', [
            'organizationName' => $this->organization->name(),
            'cards' => is_array($answers) ? $this->cards($answers) : [],
            'unavailable' => is_array($answers) ? null : $answers,
            'signInReturnTo' => $this->urls->route('portal.classes', [], false),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * The cards, one for each course, in the order its first class comes in the answer.
     *
     * @param  list<Answer>  $answers  The classes, as listEvents answers them, the soonest first.
     * @return list<PublicCourseCard>
     */
    private function cards(array $answers): array
    {
        $zone = $this->organization->zone();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $span = CalendarSpan::of(CalendarQuery::fromQuery([]), $today);
        $cards = [];
        foreach ($answers as $answer) {
            $line = CalendarLines::line($answer, $this->urls->to('/events/'.rawurlencode($answer->id)), $zone, $span);
            if (! $line instanceof CalendarEvent) {
                continue;
            }
            $key = $answer->course === null ? 'event '.$answer->id : $answer->course->id;
            $cards[$key] ??= PublicCourseCard::of($answer, $line);
            $cards[$key]->add($line, $today);
        }

        return array_values($cards);
    }

    /**
     * The published classes for everyone still to come, every page of them, as the server orders them.
     *
     * @return list<Answer>|string The classes; where they cannot be read, the server's words for why, or
     *                             empty where it gave none.
     */
    private function classes(): array|string
    {
        $classes = [];
        $cursor = null;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            try {
                $answer = $this->pool->listEvents(
                    state: 'published',
                    audience: EventAudience::Everyone,
                    type: EventType::ClassValue,
                    coming: true,
                    cursor: $cursor,
                    limit: CalendarFeed::PAGE,
                )->answer();
            } catch (UnexpectedAnswer $failure) {
                $this->log->warning('The classes could not be read', ['reason' => $failure->getMessage()]);

                return '';
            }
            if ($answer instanceof Refusal) {
                return $this->refusals->forPerson($answer, 'listEvents')->message;
            }
            array_push($classes, ...$answer->items);
            $cursor = $answer->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $classes;
    }
}
