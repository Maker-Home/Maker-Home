<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Http\Controllers\Admin\Sessions\SessionAccessChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Sessions\EditableFieldChoices;
use App\Services\Admin\Sessions\SessionChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\Sessions\WhoCanComeForm;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/programs/new`: a new program's page (docs/design.md EVT-1, EVT-5, R570, D317), the program's page
 * empty (admin/programs/show.blade.php with no program), which the list's New program leads to: the same
 * head and sections, with Back alone to the list, Create where Save stands, and no More and no Discard;
 * its form is sent as a page, and Create leads to the new program's page. Without the permission to make a
 * program its fields and Create are drawn disabled with the kit's sentence ({@see NoPermission}). Its
 * fields are its name, text, categories and certifications, each a line of pills that adds through a
 * search by name and reads nothing when the page opens, who it is for, whether its classes ask the place's
 * agreements, each of the organization's age bands on its own, the usual arrangements of a class and its roster type, the roster types from
 * listRosterTypes, starting on the standard roster. Its prices are typed in the organization's currency, as readOrganization
 * answers it. The API still decides whether the person may make one when the form is sent. The form carries
 * an idempotency key ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not
 * known, so a second press makes no second program (API-4). After its prices, the tax class of the seat and
 * of the materials fee of every class of it, as the program's change form asks them
 * ({@see ProgramTaxClasses::choices()}), each at the class of its type. Whether its classes ask for a review,
 * on to start, and the documents it carries and the Store items it lists, nothing chosen, as the program's own
 * page draws them ({@see CarriedDocuments}, {@see ListedItemsChoice}).
 */
final readonly class ShowCreateProgram
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The organization's currency and age bands.
     * @param  SessionChoices  $choices  The roster types to choose among.
     * @param  CurrentPerson  $access  Whether the person may call `changeCertification`, whose permission the server asks of what the program grants, and may change or make the program, and so choose its roster type.
     * @param  SessionAccessChoices  $accessChoices  The areas and tools a class's registrations may open.
     * @param  EditableFieldChoices  $editableFields  The fields its instructors can be let edit.
     * @param  ProgramTaxClasses  $taxClasses  The tax classes the lines of every class of it are offered.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  CarriedDocuments  $documents  The documents it may carry.
     * @param  ListedItemsChoice  $items  The Store items it may list.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private SessionChoices $choices,
        private CurrentPerson $access,
        private SessionAccessChoices $accessChoices,
        private EditableFieldChoices $editableFields,
        private ProgramTaxClasses $taxClasses,
        private UrlGenerator $urls,
        private CarriedDocuments $documents,
        private ListedItemsChoice $items,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): View
    {
        // Who is calling, alone; then everything the form offers, together with the organization.
        $this->access->token();
        $rosterTypes = $this->pool->listRosterTypes();
        $fields = $this->editableFields->ask();
        $areas = $this->accessChoices->askAreas($this->pool);
        $tools = $this->accessChoices->askTools($this->pool);
        $taxTable = $this->access->mayCall('readTaxTable') ? $this->pool->readTaxTable() : null;
        $documents = $this->documents->askFirstPage();
        $items = $this->items->askFirstPage($this->pool);

        return $this->views->make('admin.programs.show', [
            'program' => null,
            'newType' => in_array(FormInput::query($request, ProgramInput::TYPE), ['class', 'event'], true) ? FormInput::query($request, ProgramInput::TYPE) : null,
            'pastSessions' => null,
            'steps' => Steps::backAlone($this->urls->route(ProgramList::ROUTE), 'Programs'),
            'saveWhyOff' => $this->access->mayCall('createProgram') ? null : NoPermission::WORDS,
            'pictureNotSaved' => null,
            'linksNotSaved' => null,
            'taxClassesNotSaved' => null,
            'othersSaved' => null,
            'idempotencyKey' => $this->keys->forForm($request, CreateProgram::FORM),
            'currency' => $this->organization->organization()->currency ?? '',
            'mayGrant' => $this->access->mayCall('changeCertification'),
            'rosterTypes' => $this->choices->rosterTypes($rosterTypes),
            'mayManage' => $this->access->mayCall('createProgram'),
            'editableFields' => $this->editableFields->offered($fields),
            'accessChoices' => $this->accessChoices->aroundAnswered(null, null, $areas?->answer(), $tools?->answer()),
            'taxChoices' => $this->taxClasses->choicesAnswered($taxTable?->answer()),
            'documentRows' => $this->documents->rows([], $request, $documents, requiredLeftOut: true),
            'links' => ProgramLinksInput::drawnNew($request),
            'linksWhyOff' => $this->access->mayCall('setProgramLinks') ? null : NoPermission::WORDS,
            'documentsCarried' => CarriedDocuments::carried([]),
            'itemRows' => $this->items->chosenAnswered([], $items?->answer()),
            'itemsListed' => ListedItemsChoice::listed(null),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'newWhoCanCome' => WhoCanComeForm::newGroup($this->organization->organization()->ageBands ?? [0]),
        ]);
    }
}
