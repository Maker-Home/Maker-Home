<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\CurrentToken;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequest;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\ClassCatalog;
use App\Support\Portal\MessageThread;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\ProgramCard;
use App\Support\Portal\SessionRequestWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/classes`: the catalog of the classes a person can come to, with their requests for classes
 * (docs/design.md EVT-17, POR-8), for every person signed in.
 *
 * The catalog. The main column holds the programs of type Class the server lists to the person, grouped as
 * the visitor's Classes page groups them ({@see ClassCatalog}): by category, A to Z, a program under every
 * category it names, "Other classes" last, with the two views, All classes and Coming up, the search by name,
 * which the server searches, and the chips of the groups, each kept in the address. Each program is a card
 * ({@see ProgramCard}), one link to the program's page in the modal. Where none is listed, "No classes to
 * show"; where the address narrows them to none, "No results." with Show all classes. The programs are read
 * whole ({@see ClassesReader}). A refusal of a list is drawn in its place, in the server's words.
 *
 * The side holds "You're interested in", each open request of the person by its program's name or the name
 * typed for a suggestion, with the days and times in one line, Message the steward on a suggestion that names
 * an area, with the number of messages where there are some, which opens the thread in the modal
 * ({@see ShowSuggestionMessages}), or is drawn disabled with "This area has no steward yet." where the server
 * says the person may not write, and Not interested behind the kit's "are you sure"
 * ({@see WithdrawSessionRequest}), or "Nothing yet"; and "Suggest a class", which opens its form
 * ({@see ShowSuggestProgram}).
 *
 * The head has one button, Interested in teaching, a plain link to the Teaching page (POR-12). The page holds
 * nothing else of teaching.
 *
 * Every press acts in place (public/assets/parts.js): Not interested, the program's page and Suggest a
 * class, each opened in the modal, redraw the two lists ({@see self::LISTS}); a view, the search and a chip
 * redraw the catalog ({@see self::CATALOG}).
 */
final readonly class ShowClasses
{
    /** The page's title, which is its entry in the member's menu. */
    public const string TITLE = 'Classes';

    /** The part that holds the catalog, which a view, the search and a chip redraw. */
    public const string CATALOG = 'classPrograms';

    /** The parts a request made or withdrawn redraws: "You're interested in", with its refusal, and the catalog, whose cards say whether the person is interested. */
    public const string LISTS = 'sessionRequests '.self::CATALOG;

    /**
     * @param  ClassesReader  $reader  The programs and the requests.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  Each program's page, and the forms.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ClassesReader $reader,
        private PortalPerson $person,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose address chooses the view, the words searched for and the group.
     */
    public function __invoke(Request $request): Response
    {
        $chosen = ClassCatalog::chosen($request);
        // Who is calling, alone; then the programs and the person's requests, together.
        $token = $this->person->token();
        $askedPrograms = $this->reader->askPrograms($chosen->sent());
        $askedRequests = $token instanceof CurrentToken ? $this->reader->askOpenRequests($token->person->id) : null;

        $zone = $this->organization->zone();
        $programs = $this->reader->programs($askedPrograms, $chosen->sent());
        $requests = $token instanceof CurrentToken ? $this->reader->openRequests($token->person->id, $askedRequests) : ($token ?? PortalRefusals::unreadable());
        $cards = is_array($programs) ? array_map(fn (Program $program): ProgramCard => ProgramCard::of($program, $this->urls->route('portal.classes.program', ['programId' => $program->id]), $zone), $programs) : [];
        $groups = ClassCatalog::groups($cards, static fn (ProgramCard $card): array => $card->categories);
        $page = $this->urls->route('portal.classes');

        return new Response($this->views->make('portal.classes.index', [
            'chosen' => $chosen,
            'groups' => $chosen->shown($groups, static fn (ProgramCard $card): bool => $card->scheduled),
            'chips' => $chosen->chips($page, $groups),
            'views' => $chosen->views($page),
            'page' => $page,
            'programsRefused' => $programs instanceof Refusal ? $this->refusals->forPerson($programs, 'listPrograms') : null,
            'requests' => is_array($requests) ? array_map(fn (SessionRequest $request): array => [
                'id' => $request->id,
                'name' => $request->program !== null ? $request->program->name : ($request->suggestion !== null ? $request->suggestion->name : ''),
                'when' => SessionRequestWords::when($request->weekdays, $request->timesOfDay),
                'withdraw' => $this->urls->route('portal.classes.withdraw', ['sessionRequestId' => $request->id]),
                'etag' => $request->etag,
                'message' => $request->suggestion?->area !== null ? [
                    'href' => $this->urls->route('portal.classes.suggestions.messages', ['sessionRequestId' => $request->id]),
                    'words' => MessageThread::stewardButton($request->messageCount),
                    'disabled' => $request->mayMessage ? null : MessageThread::NO_STEWARD,
                ] : null,
            ], $requests) : [],
            'requestsRefused' => $requests instanceof Refusal ? $this->refusals->forPerson($requests, $token instanceof CurrentToken ? 'listPersonSessionRequests' : 'readCurrentToken') : null,
            'suggest' => $this->urls->route('portal.classes.suggest'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
