<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\Http\Controllers\Admin\Programs\ProgramPictureInput;
use App\Http\Controllers\Admin\Sessions\Listings\ListingChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
 * W-54, D317), in two steps.
 *
 * With no `program` and no `from`, or with `?program=new`, which opens it with New program… chosen as the
 * combobox's last row does with script off, it is the pick (admin/sessions/pick.blade.php): one card, Program, the
 * combobox over the programs (admin.picks.programs) with New program… its last row, which unfolds on the same
 * page the fields of a new program of type Event, how people register among them, and Next, which
 * {@see PickSessionProgram} answers. `?hold=1` is Book an area, carried through the pick. Back leads to the
 * list.
 *
 * With `program` it is the second step, Schedule a session, drawn by the session's own view with no session
 * (admin/sessions/show.blade.php) for every way in: the pick, a program's page, the demand board and Book an
 * area. `?from=` is Duplicate: the program is the session's it starts from, and the server fills what is left
 * empty from that session. The page always knows its program as it is drawn: its title is followed by the
 * program's name, its facts stand read only in the card The program, its terms and access start as the
 * program's, and who teaches it is searched among a class's instructors (EVT-11) or the whole roll for an
 * event's hosts. Back leads to where it was opened from: the pick (`picked`), the session it duplicates, or
 * the program. The form carries an idempotency key for the session and one for the repeat its Repeat may ask
 * ({@see CreateSession::REPEAT_KEY}). Without the permission to make a session every field and the button
 * are drawn disabled with the kit's sentence; the links without the permission to set them, and the
 * instructors without the permissions to set them and to search. Where the pick made the program and its
 * picture was refused, the page says so ({@see ProgramPictureInput::notSaved()}).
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
     * @param  AdminFeedback  $feedback  What the pick left: a new program's picture refused.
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
     * @param  Request  $request  The request, with `from`, `hold`, `program` or `picked` in its query.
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
        $programId = $fromId === null ? FormInput::query($request, 'program') : null;
        if ($fromId === null && ($programId === null || $programId === SessionInput::NEW_PROGRAM)) {
            return $this->pick($request, $hold, $programId);
        }
        $askedFrom = $fromId === null ? null : $this->pool->readSession($fromId);
        $askedProgram = $programId === null ? null : $this->pool->readProgram($programId);
        $askedListings = $hold ? null : $this->listings->askForNew();
        $areas = $this->pool->listSessionAreas(limit: SessionChoices::MOST);
        $accessAreas = $this->accessChoices->askAreas($this->pool);
        $accessTools = $this->accessChoices->askTools($this->pool);
        $from = $askedFrom?->answer();
        if ($from instanceof Refusal) {
            return $this->responses->refusedPage($from, 'readSession', 'New session');
        }
        // A duplicate's program is the session's it starts from, read as the program scheduled is.
        $program = $from instanceof Session ? $this->programOf($this->pool->readProgram($from->program->id)->answer()) : $this->programOf($askedProgram?->answer());
        // What it starts with where nothing is typed: a program's access, or a duplicate's.
        $access = $from instanceof Session ? $from->access : ($program instanceof Program ? $program->access : null);
        $isClass = $program instanceof Program && $program->type !== ProgramType::Event;
        $picked = $fromId === null && FormInput::query($request, CreateSession::PICKED) === '1';

        return new Response($this->views->make('admin.sessions.show', [
            'session' => null,
            'steps' => $this->steps($from, $program, $programId, $picked, $hold),
            'saveWhyOff' => $this->access->mayCall('createSession') ? null : NoPermission::WORDS,
            'timesOpen' => true,
            'timesSaved' => false,
            'from' => $from,
            'hold' => $hold,
            'program' => $program,
            'backToPick' => $picked,
            'listingChoices' => $hold ? null : $this->listings->forNew($from, $program instanceof Program ? $isClass : null, $askedListings),
            'areas' => $this->choices->areasOf($areas->answer()),
            'idempotencyKey' => $this->keys->forForm($request, CreateSession::FORM),
            'repeatKey' => $this->keys->forForm($request, CreateSession::REPEAT_KEY),
            'newAccess' => $access,
            'accessChoices' => $this->accessChoices->aroundAnswered($access, $program instanceof Program ? $program->lengthSeconds : null, $accessAreas?->answer(), $accessTools?->answer()),
            'links' => SessionLinksInput::drawnNew($request),
            'linksWhyOff' => $this->access->mayCall('setSessionLinks') ? null : NoPermission::WORDS,
            'instructorsProgram' => $isClass ? $program->id : null,
            'instructorsWhyOff' => $this->access->mayCall('setSessionInstructors') && $this->access->mayCall($isClass ? 'listProgramInstructors' : 'listPeople') ? null : NoPermission::WORDS,
            'pictureNotSaved' => ProgramPictureInput::notSaved($this->feedback),
        ])->render());
    }

    /**
     * The pick, New session's first step: the program, or New program… with its fields.
     *
     * @param  Request  $request  The request.
     * @param  bool  $hold  Whether it is Book an area.
     * @param  ?string  $chosen  What Program holds as it is drawn: New program… where the page was opened for it ({@see SessionInput::NEW_PROGRAM}), as the combobox's last row does with script off; null for none.
     */
    private function pick(Request $request, bool $hold, ?string $chosen): Response
    {
        $askedItems = $this->items->askFirstPage($this->pool);

        return new Response($this->views->make('admin.sessions.pick', [
            'steps' => Steps::backAlone($this->urls->route(ManagedSessionList::ROUTE), 'Sessions'),
            'saveWhyOff' => $this->access->mayCall('createSession') ? null : NoPermission::WORDS,
            'hold' => $hold,
            'programChosen' => $chosen,
            'programKey' => $this->keys->forForm($request, PickSessionProgram::PROGRAM_KEY),
            'itemRows' => $this->items->chosenAnswered([], $askedItems?->answer()),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'newWhoCanCome' => WhoCanComeForm::newGroup($this->organization->organization()->ageBands ?? [0]),
        ])->render());
    }

    /**
     * Back alone: to the pick where the page was opened from it; to the session Duplicate starts from, by its
     * name; to the program Schedule a session is for, by its name.
     *
     * @param  ?Session  $from  The session it starts from, as readSession answered it.
     * @param  Program|ShownRefusal|null  $program  The program scheduled, as readProgram answered it.
     * @param  ?string  $programId  The id of the program Schedule a session is for.
     * @param  bool  $picked  Whether the page was opened from the pick.
     * @param  bool  $hold  Whether it is Book an area, whose pick is Book an area's.
     */
    private function steps(?Session $from, Program|ShownRefusal|null $program, ?string $programId, bool $picked, bool $hold): Steps
    {
        return match (true) {
            $from !== null => Steps::backAlone($this->urls->route('admin.sessions.show', ['sessionId' => $from->id]), $from->title),
            $picked => Steps::backAlone($this->urls->route('admin.sessions.new', $hold ? ['hold' => '1'] : []), 'New session'),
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
