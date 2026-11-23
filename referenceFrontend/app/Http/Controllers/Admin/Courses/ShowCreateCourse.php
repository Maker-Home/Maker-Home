<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\EventAccessChoices;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EditableFieldChoices;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/courses/new`: the form for a new course (docs/design.md EVT-1, EVT-5, R570), its own page,
 * which the list opens in a modal: its name, text, categories, who it is for, whether agreements are required and the usual
 * arrangements of a class and its roster type, the categories from listEventCategories and the roster types
 * from listRosterTypes, starting on the standard roster. Its prices are typed in the organization's currency, as readOrganization
 * answers it. Whether the person may make one is the API's answer when the form is sent. The form carries
 * an idempotency key ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not
 * known, so a second press makes no second course (API-4). After its prices, the tax class of the seat and
 * of the materials fee of every class of it, as the course's change form asks them
 * ({@see CourseTaxClasses::choices()}), each at the class of its type.
 */
final readonly class ShowCreateCourse
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  EventChoices  $choices  The categories and the certifications to tick, and the roster types to choose among.
     * @param  CurrentPerson  $access  Whether the person may manage certifications, and so choose what the course grants, and courses, and so choose its roster type.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a class's registrations may open.
     * @param  EditableFieldChoices  $editableFields  The fields its instructors can be let edit.
     * @param  CourseTaxClasses  $taxClasses  The tax classes the lines of every class of it are offered.
     */
    public function __construct(
        private Factory $views,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private EventChoices $choices,
        private CurrentPerson $access,
        private EventAccessChoices $accessChoices,
        private EditableFieldChoices $editableFields,
        private CourseTaxClasses $taxClasses,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): View
    {
        return $this->views->make('admin.courses.create', [
            'idempotencyKey' => $this->keys->forForm($request, CreateCourse::FORM),
            'currency' => $this->organization->organization()->currency ?? '',
            'categories' => $this->choices->categories(),
            'certifications' => $this->access->holds(PermissionKey::CertificationsCertificationView) ? $this->choices->certifications() : null,
            'mayGrant' => $this->access->holds(PermissionKey::CertificationsCertificationManage),
            'rosterTypes' => $this->choices->rosterTypes(),
            'mayManage' => $this->access->holds(PermissionKey::EventsCourseManage),
            'editableFields' => $this->editableFields->offered(),
            'accessChoices' => $this->accessChoices->around(null, null),
            'taxChoices' => $this->taxClasses->choices(),
        ]);
    }
}
