<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The records an operation of the certifications part names in its body (docs/design.md CERT-1, CERT-4,
 * PRM-5, SEC-10): a certification, found, not deleted, taken for update until the operation's
 * transaction ends and asked of the one permission function with the operation's own permission; and a
 * course, found and not retired. One that does not exist, is deleted or retired, or is not the caller's is
 * answered alike, `unknownReference`, so an area's steward cannot tell a certification outside their area
 * from none. It also finds the person a caller stands for, who is named as granting or revoking.
 */
final readonly class CertificationReferences
{
    /**
     * @param  Certifications  $certifications  Finds a certification.
     * @param  Courses  $courses  Finds a course.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches a certification.
     * @param  PersonRecords  $people  The person a caller stands for.
     */
    public function __construct(
        private Certifications $certifications,
        private Courses $courses,
        private PermissionAnswer $permissions,
        private PersonRecords $people,
    ) {}

    /**
     * The certification a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  string  $certificationId  The certification's id as sent.
     * @param  string  $field  The field that named it.
     * @return Certification|Refusal A refusal with code `unknownReference` for a certification not found,
     *                               or that the second factor is needed where only that stands in the way.
     */
    public function certification(Caller $caller, Permission $permission, string $certificationId, string $field): Certification|Refusal
    {
        $certification = $this->certifications->inUseForUpdate($certificationId);
        $answer = $certification === null ? null : $this->permissions->forRecord($caller, $permission, $certification);
        if ($answer === true) {
            return $certification;
        }
        if ($answer instanceof Refusal && $answer->code === RefusalCode::SecondFactorNeeded) {
            return $answer;
        }

        return self::unknown($field, 'There is no such certification.');
    }

    /**
     * The course a body names, or none.
     *
     * @param  ?string  $courseId  The course's id as sent; null where the body names none.
     * @param  string  $field  The field that named it.
     * @return Course|Refusal|null Null for none; a refusal with code `unknownReference` for a course not
     *                             found or retired.
     */
    public function courseOrNone(?string $courseId, string $field): Course|Refusal|null
    {
        if ($courseId === null) {
            return null;
        }
        $course = $this->courses->record($courseId);

        return $course !== null && $course->retired_at === null ? $course : self::unknown($field, 'There is no such course.');
    }

    /**
     * The person a caller stands for; null for a key alone.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function personOf(Caller $caller): ?Person
    {
        return $caller->personId === null ? null : $this->people->find($caller->personId->value);
    }

    /**
     * The refusal of a body that names a record the caller may not use.
     *
     * @param  string  $field  The field.
     * @param  string  $words  What the field's refusal says.
     */
    private static function unknown(string $field, string $words): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, $words.' Choose one from the list.', "{$field} names no record the caller may use here.", [$field => $words]);
    }
}
