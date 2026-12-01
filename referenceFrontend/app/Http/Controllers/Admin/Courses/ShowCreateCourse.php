<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiPool;
use App\Http\Controllers\Admin\Events\EventAccessChoices;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EditableFieldChoices;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/courses/new`: a new course's page (docs/design.md EVT-1, EVT-5, R570, D317), the course's page
 * empty (admin/courses/show.blade.php with no course), which the list's New course leads to: the same
 * head and sections, with Back alone to the list, Create where Save stands, and no More and no Discard;
 * its form is sent as a page, and Create leads to the new course's page. Without the permission to make a
 * course its fields and Create are drawn disabled with the kit's sentence ({@see NoPermission}). Its
 * fields are its name, text, categories, who it is for, whether agreements are required and the usual
 * arrangements of a class and its roster type, the categories from listEventCategories and the roster types
 * from listRosterTypes, starting on the standard roster. Its prices are typed in the organization's currency, as readOrganization
 * answers it. The API still decides whether the person may make one when the form is sent. The form carries
 * an idempotency key ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not
 * known, so a second press makes no second course (API-4). After its prices, the tax class of the seat and
 * of the materials fee of every class of it, as the course's change form asks them
 * ({@see CourseTaxClasses::choices()}), each at the class of its type.
 */
final readonly class ShowCreateCourse
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  EventChoices  $choices  The categories and the certifications to tick, and the roster types to choose among.
     * @param  CurrentPerson  $access  Whether the person may call `changeCertification`, whose permission the server asks of what the course grants, and may change or make the course, and so choose its roster type.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a class's registrations may open.
     * @param  EditableFieldChoices  $editableFields  The fields its instructors can be let edit.
     * @param  CourseTaxClasses  $taxClasses  The tax classes the lines of every class of it are offered.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private EventChoices $choices,
        private CurrentPerson $access,
        private EventAccessChoices $accessChoices,
        private EditableFieldChoices $editableFields,
        private CourseTaxClasses $taxClasses,
        private UrlGenerator $urls,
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
        $categories = $this->pool->listEventCategories(limit: EventChoices::MOST);
        $certifications = $this->access->mayCall('listCertifications') ? $this->pool->listCertifications(limit: EventChoices::MOST) : null;
        $rosterTypes = $this->pool->listRosterTypes();
        $fields = $this->editableFields->ask();
        $areas = $this->accessChoices->askAreas($this->pool);
        $tools = $this->accessChoices->askTools($this->pool);
        $taxTable = $this->access->mayCall('readTaxTable') ? $this->pool->readTaxTable() : null;

        return $this->views->make('admin.courses.show', [
            'course' => null,
            'steps' => Steps::backAlone($this->urls->route(CourseList::ROUTE), 'Courses'),
            'saveWhyOff' => $this->access->mayCall('createCourse') ? null : NoPermission::WORDS,
            'pictureNotSaved' => null,
            'taxClassesNotSaved' => null,
            'othersSaved' => null,
            'idempotencyKey' => $this->keys->forForm($request, CreateCourse::FORM),
            'currency' => $this->organization->organization()->currency ?? '',
            'categories' => $this->choices->categoriesOf($categories->answer()),
            'certifications' => $certifications === null ? null : $this->choices->certifications($certifications),
            'mayGrant' => $this->access->mayCall('changeCertification'),
            'rosterTypes' => $this->choices->rosterTypes($rosterTypes),
            'mayManage' => $this->access->mayCall('createCourse'),
            'editableFields' => $this->editableFields->offered($fields),
            'accessChoices' => $this->accessChoices->aroundAnswered(null, null, $areas?->answer(), $tools?->answer()),
            'taxChoices' => $this->taxClasses->choicesAnswered($taxTable?->answer()),
        ]);
    }
}
