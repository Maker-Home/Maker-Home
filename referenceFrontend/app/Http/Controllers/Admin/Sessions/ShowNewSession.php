<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\Http\Controllers\Admin\Sessions\Listings\ListingChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Sessions\SessionChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\Sessions\WhoCanComeForm;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/new`: New session (createSession, docs/design.md EVT-1, EVT-11, W-39 steps 1 and 2,
 * W-54, D317; section 3.5 of the shape), drawn by the session's own view with no session
 * (admin/sessions/show.blade.php), under the record head with Back alone, its button (Create, or Book the
 * area) that can be pressed from the start, and neither More nor Discard.
 *
 * Details asks the program first: a combobox over the programs (admin.picks.programs), each row with its type
 * and its next session, and New program… its last row, which unfolds on the same page the fields of a new
 * program of type Event: its name, description and picture, its categories, who can attend, whether it asks
 * agreements, its pricing levels and seats, the terms its sessions start with and its Store items. Then,
 * for this session, whether it is private and its note. Beside them, where the program is known as the page
 * is drawn, its facts read only with the line that they are set on the program. Then the session's own
 * sections: Date and place, Registration and cancellation, with the session's terms behind the switch Use
 * the program's terms, Access, Links and posting, and People with who teaches it, among a class's
 * instructors (EVT-11) or from the roll for a session's hosts.
 *
 * `?program=` is Schedule a session, from a program's page or the demand board: the program is drawn as
 * words, its facts read only, and Back leads to it; `?program=new` opens the page with New program… chosen,
 * as the combobox's last row does with script off. `?from=` is Duplicate: the program is the session's it
 * starts from, as words, and the server fills what is left empty from that session; Back leads to it.
 * `?hold=1` is Book an area: private and an area are chosen, a program is asked as on New session (a rental
 * is a session of an Event program, decision 4 of the shape), and it is posted nowhere. New session and Book an area
 * lead back to the list. The form carries an idempotency key for the session, one for a new program
 * ({@see CreateSession::PROGRAM_KEY}) and one for the repeat its Repeat may ask
 * ({@see CreateSession::REPEAT_KEY}). Drawn again where a new program was made and the session refused, it
 * says so above its fields ({@see FormOutcome::partlyDone()}). Without the permission to make a session
 * every field and the button are drawn disabled with the kit's sentence; the links without the permission
 * to set them, and the instructors without the permissions to set them and to search.
 */
final readonly class ShowNewSession
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  SessionChoices  $choices  The areas and categories to choose from.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The form's idempotency keys.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the program fit to show.
     * @param  Factory  $views  Blade.
     * @param  ListingChoices  $listings  Where the session is posted when it is published.
     * @param  CurrentPerson  $access  Whether the person may make a session.
     * @param  UrlGenerator  $urls  Where Back leads.
     * @param  SessionAccessChoices  $accessChoices  The areas and tools a registration may open.
     * @param  ListedItemsChoice  $items  The Store items a new program may list.
     * @param  OrganizationTime  $organization  The organization's age bands, which a new program's Who can attend draws.
     * @param  AdminFeedback  $feedback  What the last Create left: a program made and its session refused.
     */
    public function __construct(
        private ApiPool $pool,
        private SessionChoices $choices,
        private AdminResponses $responses,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private ListingChoices $listings,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private SessionAccessChoices $accessChoices,
        private ListedItemsChoice $items,
        private OrganizationTime $organization,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `from`, `hold` or `program` in its query.
     */
    public function __invoke(Request $request): Response
    {
        $fromId = FormInput::query($request, 'from');
        if ($fromId !== null) {
            $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', 'New session');
            if ($unopened !== null) {
                return $unopened;
            }
        }
        // Who is calling, alone; then the session it starts from, the program and what the form offers, together with the organization.
        $this->access->token();
        $hold = $fromId === null && FormInput::query($request, 'hold') === '1';
        $asked = $fromId === null ? FormInput::query($request, 'program') : null;
        $fixedId = $fromId === null && $asked !== null && $asked !== SessionInput::NEW_PROGRAM ? $asked : null;
        // A program picked on the form drawn again, after a refusal or Show the program's instructors, is read as one known.
        $picked = $request->old('programId');
        $knownId = $fixedId ?? (is_string($picked) && preg_match('/\A[A-Za-z0-9]{22,64}\z/', $picked) === 1 ? $picked : null);
        $askedFrom = $fromId === null ? null : $this->pool->readSession($fromId);
        $askedProgram = $knownId === null ? null : $this->pool->readProgram($knownId);
        $askedListings = $hold ? null : $this->listings->askForNew();
        $areas = $this->pool->listSessionAreas(limit: SessionChoices::MOST);
        $accessAreas = $this->accessChoices->askAreas($this->pool);
        $accessTools = $this->accessChoices->askTools($this->pool);
        $askedItems = $this->items->askFirstPage($this->pool);
        $from = $askedFrom?->answer();
        if ($from instanceof Refusal) {
            return $this->responses->refusedPage($from, 'readSession', 'New session');
        }
        // A duplicate's program is the session's it starts from, read as the program scheduled is.
        $program = $from instanceof Session ? $this->programOf($this->pool->readProgram($from->program->id)->answer()) : $this->programOf($askedProgram?->answer());
        // What it starts with where nothing is typed: a program's access, or a duplicate's.
        $access = $from instanceof Session ? $from->access : ($program instanceof Program ? $program->access : null);
        $isClass = $program instanceof Program && $program->type !== ProgramType::Event;
        $fixed = $from !== null || $fixedId !== null;

        return new Response($this->views->make('admin.sessions.show', [
            'session' => null,
            'steps' => $this->steps($from, $program, $fixedId),
            'saveWhyOff' => $this->access->mayCall('createSession') ? null : NoPermission::WORDS,
            'timesOpen' => true,
            'timesSaved' => false,
            'from' => $from,
            'hold' => $hold,
            'program' => $program,
            'programFixed' => $fixed ? ($from->program->id ?? $fixedId) : null,
            'programChosen' => $fixed ? null : ($asked === SessionInput::NEW_PROGRAM ? SessionInput::NEW_PROGRAM : null),
            'listingChoices' => $hold ? null : $this->listings->forNew($from, $program instanceof Program ? $isClass : null, $askedListings),
            'areas' => $this->choices->areasOf($areas->answer()),
            'idempotencyKey' => $this->keys->forForm($request, CreateSession::FORM),
            'programKey' => $this->keys->forForm($request, CreateSession::PROGRAM_KEY),
            'repeatKey' => $this->keys->forForm($request, CreateSession::REPEAT_KEY),
            'newAccess' => $access,
            'accessChoices' => $this->accessChoices->aroundAnswered($access, $program instanceof Program ? $program->lengthSeconds : null, $accessAreas?->answer(), $accessTools?->answer()),
            'links' => SessionLinksInput::drawnNew($request),
            'linksWhyOff' => $this->access->mayCall('setSessionLinks') ? null : NoPermission::WORDS,
            'itemRows' => $fixed ? null : $this->items->chosenAnswered([], $askedItems?->answer()),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'newWhoCanCome' => WhoCanComeForm::newGroup($this->organization->organization()->ageBands ?? [0]),
            'instructorsProgram' => $isClass ? $program->id : null,
            'instructorsWhyOff' => $this->access->mayCall('setSessionInstructors') && $this->access->mayCall($isClass ? 'listProgramInstructors' : 'listPeople') ? null : NoPermission::WORDS,
            'programMade' => $this->feedback->kept(FormOutcome::PARTLY_DONE)['saved'] ?? null,
        ])->render());
    }

    /**
     * Back alone: to the session Duplicate starts from, by its program's name; to the program Schedule a
     * session is for, by its name; to the list of sessions otherwise.
     *
     * @param  ?Session  $from  The session it starts from, as readSession answered it.
     * @param  Program|ShownRefusal|null  $program  The program scheduled, as readProgram answered it.
     * @param  ?string  $programId  The id of the program Schedule a session is for.
     */
    private function steps(?Session $from, Program|ShownRefusal|null $program, ?string $programId): Steps
    {
        return match (true) {
            $from !== null => Steps::backAlone($this->urls->route('admin.sessions.show', ['sessionId' => $from->id]), $from->title),
            $programId !== null => Steps::backAlone($this->urls->route('admin.programs.show', ['programId' => $programId]), $program instanceof Program ? $program->name : 'the program'),
            default => Steps::backAlone($this->urls->route(ManagedSessionList::ROUTE), 'Sessions'),
        };
    }

    /**
     * The program as readProgram answered it, or its refusal fit to show; null where none was read.
     *
     * @param  Program|Refusal|null  $read  The answer.
     */
    private function programOf(Program|Refusal|null $read): Program|ShownRefusal|null
    {
        return $read instanceof Refusal ? $this->refusals->forPerson($read, 'readProgram') : $read;
    }
}
