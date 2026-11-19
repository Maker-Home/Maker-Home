<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\CourseInstructorList;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the Instructors card of a course's page draws (docs/design.md CERT-11, listCourseInstructors): a
 * page of the course's instructors, by name, each active for the course or not, or the list's refusal as
 * the page shows it, and the permissions its controls ask. Each control is drawn whether or not the admin
 * holds them, and disabled where they do not. Add an instructor needs managing the course, granting
 * certifications, and searching the roll to find the person (`mayAdd`); and, where the course names no
 * certification for its teachers yet, defining one (`mayDefineCertification`), which the page joins to the
 * course as it stands. Mark active and Mark not active need managing the course's
 * instructors. Remove needs managing the course and revoking. A name is a link where the admin may see
 * people.
 */
final readonly class CourseInstructorCard
{
    /** The query's name of the list's cursor. */
    public const string CURSOR = 'instructors';

    /** How many instructors a page of the card shows. */
    private const int PAGE = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The card's facts.
     *
     * @param  string  $courseId  The course's id.
     * @param  ?string  $cursor  The cursor of the page asked for; null for the first.
     * @return array{list: CourseInstructorList|ShownRefusal, mayAdd: bool, mayDefineCertification: bool, mayMark: bool, mayRemove: bool, mayOpen: bool}
     */
    public function of(string $courseId, ?string $cursor): array
    {
        $listed = $this->api->listCourseInstructors($courseId, $cursor, self::PAGE);

        return [
            'list' => $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listCourseInstructors') : $listed,
            'mayAdd' => $this->access->holds(PermissionKey::EventsCourseManage) && $this->access->holds(PermissionKey::CertificationsHoldingGrant) && $this->access->holds(PermissionKey::MembersPersonList),
            'mayDefineCertification' => $this->access->holds(PermissionKey::CertificationsCertificationManage),
            'mayMark' => $this->access->holds(PermissionKey::EventsCourseInstructorManage),
            'mayRemove' => $this->access->holds(PermissionKey::EventsCourseManage) && $this->access->holds(PermissionKey::CertificationsHoldingRevoke),
            'mayOpen' => $this->access->holds(PermissionKey::MembersPersonView),
        ];
    }
}
