<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\ProgramInclude;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Demand\DemandTabs;
use App\Http\Controllers\Admin\Demand\ExpiringDemand;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Money\Taxes\TaxForms;
use App\Http\Controllers\Admin\Sessions\SessionAccessChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Sessions\EditableFieldChoices;
use App\Services\Admin\Sessions\SessionChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/programs/{programId}`: one program, retired or not, drawn as its form under its head, with the
 * cards that are records of their own under the form (EVT-1, EVT-5, EVT-11, EVT-45, AGE-4, CNT-7, INS-3,
 * API-25).
 *
 * The page is the program's one Edit, every field of it filled in as the program has it now, and its save
 * sends only what was typed otherwise. Its head stays in view as the page scrolls: the way back to the list
 * and stepping through it, the program's name, Delete, behind a box that asks first and not drawn for a
 * retired program, Save, and the links to its six sections. A line of pills is drawn from the program's
 * own read and adds through a search by name. A document required for anything is left out unless the
 * program carries it. The pay is drawn where the program's read gives the arrangement. The prices are typed
 * in the organization's currency, and the form carries the program's version tag as this view read it,
 * which the save sends back. Its own fields, documents and picture are drawn disabled with the kit's
 * sentence for a person who may not manage programs, and the pay for one who may not set it; for a person
 * who may do neither the page draws no Save and says why. After a later call of the save was refused, the
 * page says that the other changes were saved. The cards act in place apart from Save: the coming sessions
 * come from the program's read as an include, for a person who may list them, with Schedule a session on a
 * program not retired, drawn disabled for one who may not make a session; the demand where the API gives
 * it; the past sessions with their counts; the instructors, each added and removed one at a time, an add
 * granting a certification and asking a reauthentication; and the directory syncs of its directory. A
 * notice stays where the program was just created and its picture or a tax class of its lines was refused.
 * It opens only for a person whose role reads every program.
 */
final readonly class ShowProgram
{
    /** The parts the save and Delete redraw: the head, and everything under it, the form among it. */
    public const string WHOLE = 'programHead programBody';

    /** The parts a row's Pause teaching, Resume teaching and Remove redraw: the instructors, and the head, which says where the program needs more of them. */
    public const string INSTRUCTORS = 'instructorsList programHead';

    /** The id of the program's form, which Save in the head sends. */
    public const string FORM_ID = 'programForm';

    /**
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  ProgramInstructorCard  $instructors  The Instructors card.
     * @param  ProgramDirectorySyncCard  $channel  The Synced program directory card.
     * @param  ExpiringDemand  $expiring  Whether the Demand card draws the expiring holders.
     * @param  UrlGenerator  $urls  The tabs of the Demand page the Demand card leads to, and the list.
     * @param  SessionChoices  $choices  The roster types to choose among.
     * @param  AdminFeedback  $feedback  What the page says of a new program's picture or tax class refused, and whether the other changes were saved before a later call was refused.
     * @param  EditableFieldChoices  $editableFields  The fields its instructors can be let edit.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  SessionAccessChoices  $accessChoices  The areas and tools a class's registrations may open.
     * @param  ProgramTaxClasses  $taxClasses  The tax classes the lines of every class of it are offered.
     * @param  CarriedDocuments  $documents  The documents it may carry.
     * @param  InstructorPayGroup  $pay  Its group Instructor pay.
     * @param  ListedItemsChoice  $items  The Store items it may list.
     * @param  ProgramSessionsCard  $past  Its past sessions, with what each counted.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private Factory $views,
        private OrganizationTime $organization,
        private ProgramInstructorCard $instructors,
        private ProgramDirectorySyncCard $channel,
        private ExpiringDemand $expiring,
        private UrlGenerator $urls,
        private SessionChoices $choices,
        private AdminFeedback $feedback,
        private EditableFieldChoices $editableFields,
        private Stepping $stepping,
        private SessionAccessChoices $accessChoices,
        private ProgramTaxClasses $taxClasses,
        private CarriedDocuments $documents,
        private InstructorPayGroup $pay,
        private ListedItemsChoice $items,
        private ProgramSessionsCard $past,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the Instructors card's cursor and the list's address in its query, and what the last sending of the form left.
     * @param  string  $programId  The program's id, from the path.
     */
    public function __invoke(Request $request, string $programId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('readProgramNeighbors', 'Program');
        if ($unopened !== null) {
            return $unopened;
        }
        $this->access->token();
        $includes = [ProgramInclude::Sessions->value, ...($this->access->mayCall('listDirectorySyncs') ? [ProgramInclude::DirectorySyncs->value] : [])];
        $program = $this->pool->readProgram($programId, implode(',', $includes))->answer();
        if ($program instanceof Refusal) {
            return $this->pages->refusedPage($program, 'readProgram', 'Program');
        }

        // Once the program is given, its cards and everything its form offers, together.
        $instructorsCursor = FormInput::query($request, ProgramInstructorCard::CURSOR);
        // An event has no instructors, so its list is not asked (EVT-1).
        $event = $program->type === ProgramType::Event;
        $askedInstructors = $event ? null : $this->instructors->ask($programId, $instructorsCursor);
        $askedChannel = $this->channel->ask($program);
        $askedExpiring = $program->demand !== null ? $this->expiring->ask() : null;
        $askedRosterTypes = $this->choices->askRosterTypes();
        $askedFields = $this->editableFields->ask();
        $askedAreas = $this->accessChoices->askAreas($this->pool);
        $askedTools = $this->accessChoices->askTools($this->pool);
        $askedTaxClasses = $this->access->mayCall('listTaxClasses') ? $this->pool->listTaxClasses() : null;
        $askedDocuments = $this->documents->askFirstPage();
        $askedItems = $this->items->askFirstPage($this->pool);
        $this->past->ask($programId);
        $classes = $this->access->mayCall('listProgramSessions')
            ? $program->included->sessions->items ?? IncludeStatus::of($program->includable, $program->includeWaiting, ProgramInclude::Sessions)?->shown() ?? $this->pages->unlessRoleRefusal('listProgramSessions') ?? IncludeStatus::Failed->shown()
            : null;
        $pay = $this->pay->ofProgram($program);

        return new Response($this->views->make('admin.programs.show', [
            'program' => $program,
            'steps' => $this->stepping->steps($request, ProgramList::ROUTE, ProgramList::OPERATION, $programId, 'admin.programs.show', 'programId') ?? Steps::backAlone($this->urls->route(ProgramList::ROUTE), 'the list'),
            'saveWhyOff' => $this->access->mayCall('changeProgram') || ($pay !== null && $pay['whyOff'] === null) ? null : NoPermission::WORDS,
            'pictureNotSaved' => ProgramPictureInput::notSaved($this->feedback),
            'linksNotSaved' => ProgramLinksInput::notSaved($this->feedback),
            'taxClassesNotSaved' => ProgramTaxClasses::notSaved($this->feedback),
            'classes' => $classes,
            'pastSessions' => $this->past->of($programId),
            'instructors' => $event ? null : $this->instructors->of($programId, $instructorsCursor, $askedInstructors),
            'viewerId' => $this->access->id(),
            'channel' => $this->channel->of($program, $askedChannel),
            'requestsLink' => $this->access->mayCall('listSessionRequests') ? $this->urls->route('admin.demand.requests', ['programId' => $program->id, ...DemandTabs::openQuery()]) : null,
            'offersLink' => $this->access->mayCall('listTeachingOffers') ? $this->urls->route('admin.demand.offers', ['programId' => $program->id, ...DemandTabs::openQuery()]) : null,
            'expiring' => $program->demand !== null && $this->expiring->shown([$program->demand], $askedExpiring),
            'currency' => $this->organization->organization()->currency ?? '',
            'mayGrant' => $this->access->mayCall('changeCertification'),
            'rosterTypes' => $this->choices->rosterTypes($askedRosterTypes),
            'mayManage' => $this->access->mayCall('changeProgram'),
            'editableFields' => $this->editableFields->offered($askedFields),
            'accessChoices' => $this->accessChoices->aroundAnswered($program->access, $program->lengthSeconds, $askedAreas?->answer(), $askedTools?->answer()),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'taxChoices' => $this->taxClasses->choicesAnswered($askedTaxClasses === null ? null : TaxForms::every($this->pool, $askedTaxClasses)),
            'documentRows' => $this->documents->rows($program->documents, $request, $askedDocuments, requiredLeftOut: true),
            'links' => ProgramLinksInput::drawn($request, $program),
            'linksWhyOff' => $this->access->mayCall('setProgramLinks') ? null : NoPermission::WORDS,
            'documentsCarried' => CarriedDocuments::carried($program->documents),
            'itemRows' => $this->items->chosenAnswered($program->itemIds, $askedItems?->answer()),
            'itemsListed' => ListedItemsChoice::listed($program->itemIds),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'pay' => $pay,
            'etag' => RecordTags::forForm($request, CreateProgram::FORM, $program->etag),
        ])->render());
    }
}
