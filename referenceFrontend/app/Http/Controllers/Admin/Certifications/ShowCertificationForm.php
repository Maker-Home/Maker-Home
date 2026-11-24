<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/new` and `GET /admin/certifications/{certificationId}/edit`: the form that
 * defines a certification or edits one (docs/design.md CERT-1, CERT-6, CERT-7): its name and description,
 * the area it is managed from, how many days a period lasts, when renewal opens and how long after expiry
 * it can still be renewed, the ways it renews, the course that grants it and the one that refreshes it,
 * and whether it may be granted by hand. The areas are offered as their tree (listAreas) where the caller
 * may see areas, and the courses not retired (listCourses) where the caller may see courses; otherwise the
 * choice is not drawn and the form leaves it as it is. Its Requirements offer the agreements: the
 * documents that must be signed and are not retired (listDocuments, `signing`), with any the certification
 * requires already ({@see RequirementRows::choices()}). An edit starts from the certification as
 * readCertification gives it, and its group Documents ticks the documents it carries, in their order, among
 * every document not deleted that the person may read ({@see CarriedDocuments}, CNT-7): a holder finds them
 * on its card among their certifications, and which of them a steward may choose is the server's to answer. A new one's form carries an idempotency key ({@see IdempotencyKeys}). The
 * list and the certification's page open it in a modal, and it is a page of its own with script off.
 */
final readonly class ShowCertificationForm
{
    /** How many courses are offered: the largest page the API gives. */
    private const int COURSES_READ = 200;

    /** How many agreements are offered: the largest page the API gives. */
    private const int AGREEMENTS_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Places  $places  The areas.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  CarriedDocuments  $documents  The documents an edited one may carry, for its group Documents.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
        private CarriedDocuments $documents,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  ?string  $certificationId  The certification edited, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $certificationId = null): Response
    {
        $title = $certificationId === null ? 'New certification' : 'Edit certification';
        $certification = null;
        if ($certificationId !== null) {
            $certification = $this->api->readCertification($certificationId);
            if ($certification instanceof Refusal) {
                return $this->pages->refusedPage($certification, 'readCertification', $title);
            }
        }
        $areas = null;
        if ($this->access->holds(PermissionKey::AccessAreaView)) {
            $listed = $this->places->all(HardwareLocationType::Area);
            if ($listed instanceof Refusal) {
                return $this->pages->refusedPage($listed, 'listAreas', $title);
            }
            $areas = AreaTree::of($listed)->choicesFor(null)->rows;
        }
        $courses = null;
        if ($this->access->holds(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView)) {
            $listed = $this->api->listCourses(limit: self::COURSES_READ);
            if ($listed instanceof Refusal) {
                return $this->pages->refusedPage($listed, 'listCourses', $title);
            }
            $courses = array_values(array_filter($listed->items, static fn (Course $course): bool => $course->retiredAt === null));
        }

        $agreements = $this->api->listDocuments(signing: true, limit: self::AGREEMENTS_READ);
        if ($agreements instanceof Refusal) {
            return $this->pages->refusedPage($agreements, 'listDocuments', $title);
        }

        return new Response($this->views->make('admin.certifications.form', [
            'title' => $title,
            'certification' => $certification,
            'areas' => $areas,
            'courses' => $courses,
            'agreements' => RequirementRows::choices($agreements->items, $certification === null ? [] : $certification->requirements),
            'documentRows' => $certification === null ? null : $this->documents->rows($certification->documents, $request),
            'documentsCarried' => $certification === null ? '' : CarriedDocuments::carried($certification->documents),
            'idempotencyKey' => $certificationId === null ? $this->keys->forForm($request, SaveCertification::FORM) : null,
        ])->render());
    }
}
