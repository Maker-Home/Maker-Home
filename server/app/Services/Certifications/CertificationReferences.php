<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The records an operation of the certifications part names in its body (docs/design.md CERT-1, CERT-4,
 * PRM-5, SEC-10): a certification, found, not deleted, taken for update until the operation's
 * transaction ends (a read's under no lock) and asked of the one permission function with the operation's own
 * permission; and a course, found and not retired. One that does not exist, is deleted or retired, or is not the caller's is
 * answered alike, `unknownReference`, so an area's steward cannot tell a certification outside their area
 * from none.
 */
final readonly class CertificationReferences
{
    /**
     * @param  Certifications  $certifications  Finds a certification.
     * @param  Courses  $courses  Finds a course.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches a certification.
     */
    public function __construct(
        private Certifications $certifications,
        private Courses $courses,
        private PermissionAnswer $permissions,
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
     * The certifications a read names, found in one statement and taken under no lock, since a read changes
     * nothing, each asked of the one permission function with the read's permission, in the order sent.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The read's permission.
     * @param  list<string>  $certificationIds  The certifications' ids as sent.
     * @param  string  $field  The field that named them.
     * @return list<Certification>|Refusal The certifications, in the order sent; a refusal with code
     *                                     `unknownReference`, the same for each, at the first not found, deleted
     *                                     or out of the caller's reach, or that the second factor is needed
     *                                     where only that stands in the way.
     */
    public function certificationsToRead(Caller $caller, Permission $permission, array $certificationIds, string $field): array|Refusal
    {
        $found = $this->certifications->inUseAmong($certificationIds);
        $certifications = [];
        foreach ($certificationIds as $certificationId) {
            $certification = $found[$certificationId] ?? null;
            $answer = $certification === null ? null : $this->permissions->forRecord($caller, $permission, $certification);
            if ($answer instanceof Refusal && $answer->code === RefusalCode::SecondFactorNeeded) {
                return $answer;
            }
            if ($certification === null || $answer !== true) {
                return self::unknown($field, 'There is no such certification.');
            }
            $certifications[] = $certification;
        }

        return $certifications;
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

        return $course !== null && $course->retired_at === null ? $course : self::unknownCourse($field);
    }

    /**
     * The refusal of a body that names a course the caller may not use, alike for one not found, retired, or out
     * of the caller's reach.
     *
     * @param  string  $field  The field that named it.
     */
    public static function unknownCourse(string $field): Refusal
    {
        return self::unknown($field, 'There is no such course.');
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
