<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramList;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\Session as EventAnswer;
use App\ApiClient\SessionList;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\SignIn\SignedInSession;
use App\Support\Addresses\Addresses;
use App\Support\Calendar\CalendarLines;
use App\Support\Portal\ClassCatalog;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * `GET /classes`: the visitor's Classes page (docs/design.md POR-8, EVT-17, EVT-41), in the public layout,
 * beside the calendar: every program the organization teaches, grouped by category.
 *
 * It reads, in one round, listPrograms with no token, every page by its cursor, as the server answers a
 * visitor: every class program not retired, whole; and listSessions, the published
 * classes for everyone still to come, as the calendar's list reads it, for the seats of each program's next
 * class. A program is a card ({@see PublicProgramCard}) under every category it names, the groups A to Z by
 * name and "Other classes", the programs that name none, last; the page counts each program once. A program
 * that needs more instructors and has no class coming stands in the fold at the end, "Programs looking for
 * an instructor", with the one button Interested in teaching, which signs the visitor in and comes back to
 * the member's form (EVT-41), and in no group.
 *
 * The groups, the address's three words (the view, the words searched for and the group chosen by its chip)
 * and the chips are the catalog's ({@see ClassCatalog}), as the member's Classes page has them. A chip, a
 * view and the search each redraw the part of the page that holds the groups in place ({@see self::LIST}).
 * A group with nothing coming says so under its heading.
 *
 * A person signed in is sent on to their own Classes page. Where the programs cannot be read the page says
 * so, never that there are none; where the classes alone cannot, the cards say nothing of seats. Like the
 * home, it may be kept for a minute.
 */
final readonly class ShowClasses
{
    /** The page's title, and the menu's entry. */
    public const string TITLE = 'Classes';

    /** The part a chip, a view and the search redraw. */
    public const string LIST = 'publicClasses';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private OrganizationTime $organization,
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
        $chosen = ClassCatalog::chosen($request);
        $sent = $chosen->sent();
        $firstPrograms = $this->pool->listPrograms(search: $sent, type: ProgramType::ClassValue, limit: CalendarFeed::PAGE);
        $firstClasses = $this->pool->listSessions(state: 'published', audience: ProgramAudience::Everyone, type: ProgramType::ClassValue, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $programs = $this->programs($firstPrograms, $sent);
        $classes = $this->classes($firstClasses);
        $cards = is_array($programs) ? $this->cards($programs, is_array($classes) ? $classes : []) : [];
        $groups = ClassCatalog::groups(array_values(array_filter($cards, static fn (PublicProgramCard $card): bool => ! self::inFold($card))), static fn (PublicProgramCard $card): array => $card->categories);
        $page = $this->urls->route('public.classes');
        $shown = static fn (PublicProgramCard $card): bool => ! $chosen->coming || $card->scheduled();

        return new Response($this->views->make('public.classes.index', [
            'organizationName' => $this->organization->name(),
            'unavailable' => is_array($programs) ? null : $programs,
            'count' => count(array_filter($cards, $shown)),
            'groups' => $chosen->shown($groups, static fn (PublicProgramCard $card): bool => $card->scheduled()),
            'chosen' => $chosen,
            'chips' => $chosen->chips($page, $groups),
            'views' => $chosen->views($page),
            'page' => $page,
            // The fold stands under every group, and under none chosen alone or in the view of what is coming.
            'fold' => $chosen->group === null && ! $chosen->coming ? array_values(array_filter($cards, self::inFold(...))) : [],
            'teach' => $this->urls->route('signIn.start', ['returnTo' => $this->urls->route('portal.teaching.applications.new', [], false)]),
            'signInReturnTo' => $this->urls->route('portal.classes', [], false),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * Whether a card stands in the fold of the programs looking for an instructor: it needs more instructors
     * and has no class coming (EVT-41).
     *
     * @param  PublicProgramCard  $card  The card.
     */
    private static function inFold(PublicProgramCard $card): bool
    {
        return $card->needsInstructors && ! $card->scheduled();
    }

    /**
     * The cards, one for each program, in the server's order, each leading to the program's own page.
     *
     * @param  list<Program>  $programs  The programs, as listPrograms answers them to a visitor.
     * @param  list<EventAnswer>  $classes  The classes for everyone still to come.
     * @return list<PublicProgramCard>
     */
    private function cards(array $programs, array $classes): array
    {
        $zone = $this->organization->zone();
        $byId = [];
        foreach ($classes as $class) {
            $byId[$class->id] = $class;
        }
        $cards = [];
        foreach ($programs as $program) {
            $next = $program->nextSession === null ? null : ($byId[$program->nextSession->id] ?? null);
            $line = $next === null ? null : CalendarLines::line($next, $this->addresses->session($next), $zone);
            $cards[] = PublicProgramCard::of($program, $this->addresses->program($program), $line);
        }

        return $cards;
    }

    /**
     * Every program the server answers a visitor for the search, every page by its cursor.
     *
     * @param  PendingCall<ProgramList>  $first  The first page, sent with the round.
     * @param  ?string  $search  The words searched for; null for none.
     * @return list<Program>|string The programs; where they cannot be read, the server's words for why, or
     *                              empty where it gave none.
     */
    private function programs(PendingCall $first, ?string $search): array|string
    {
        $items = [];
        $call = $first;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            $result = $this->getResult($call, 'listPrograms');
            if (! $result instanceof ProgramList) {
                return $result;
            }
            array_push($items, ...$result->items);
            if ($result->nextCursor === null) {
                break;
            }
            $call = $this->pool->listPrograms(search: $search, type: ProgramType::ClassValue, cursor: $result->nextCursor, limit: CalendarFeed::PAGE);
        }

        return $items;
    }

    /**
     * Every published class for everyone still to come, every page by its cursor.
     *
     * @param  PendingCall<SessionList>  $first  The first page, sent with the round.
     * @return list<EventAnswer>|string The classes; where they cannot be read, the server's words for why.
     */
    private function classes(PendingCall $first): array|string
    {
        $items = [];
        $call = $first;
        for ($page = 0; $page < CalendarFeed::MOST_PAGES; $page++) {
            $result = $this->getResult($call, 'listSessions');
            if (! $result instanceof SessionList) {
                return $result;
            }
            array_push($items, ...$result->items);
            if ($result->nextCursor === null) {
                break;
            }
            $call = $this->pool->listSessions(state: 'published', audience: ProgramAudience::Everyone, type: ProgramType::ClassValue, coming: true, cursor: $result->nextCursor, limit: CalendarFeed::PAGE);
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
    private function getResult(PendingCall $call, string $operation): object|string
    {
        try {
            $result = $call->answer();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('A list of the Classes page could not be read', ['operation' => $operation, 'reason' => $failure->getMessage()]);

            return '';
        }

        return $result instanceof Refusal ? $this->refusals->forPerson($result, $operation)->message : $result;
    }
}
