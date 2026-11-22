<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Contract\StringFormat;
use App\Enums\Permissions\GivenWithin;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Requirements\Requirement;
use App\Http\Resources\Roles\RoleLevels;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\Contract\ReadAlone;
use App\Support\Permissions\AreaLevels;
use App\Support\PublicId;

/**
 * A certification, as the API gives it (docs/design.md CERT-1, CERT-6, CERT-7, CERT-15, PRM-3, PRM-5): the record
 * that a person has completed something, as an admin defines it, with the permissions it carries. One
 * shape for its read, a row of its list and every write to it; a row leaves out what requires it. It carries
 * documents, such as a tool's procedure, each given to a caller who may read it, and every one to whoever
 * manages the certification (CNT-7, CNT-2), and names what a person must have before it is granted to them.
 */
final readonly class Certification
{
    /**
     * @param  PublicId  $id  The certification's id.
     * @param  string  $name  What the organization calls it, 1 to 100 characters.
     * @param  string  $description  What it is, as plain text, up to 2000 characters; empty for none.
     * @param  ?AreaSummary  $area  The area it is managed from, whose steward defines, grants and revokes it; null for none, which makes it the organization's as a whole. It says nothing of what the certification opens.
     * @param  ?int  $validityDays  How many days a period of it lasts, the first day and the last included; null where it never expires.
     * @param  ?string  $validityAppliesFrom  The day a change of the validity period took effect: no holder's period counts its days from before it. Null where the period was never changed.
     * @param  int  $renewalOpensDays  How many days before a period's last day renewal opens, when a holding is due for renewal.
     * @param  int  $renewableDaysAfterExpiry  How many days after a period's last day a holding, expired, can still be renewed, before it lapses.
     * @param  list<RenewalMethod>  $renewalMethods  The ways it may be renewed; empty where it is earned again from the start each time.
     * @param  ?CourseSummary  $course  The course whose completion grants it; null for none.
     * @param  ?CourseSummary  $refresherCourse  The course that refreshes it; null for none.
     * @param  bool  $grantedByHand  Whether a person allowed to grant it may grant it by hand, after a one-to-one check.
     * @param  bool  $requiresIdCheck  Whether it is granted only to a person whose ID check is on record, however it is granted, but by an import.
     * @param  bool  $removesFromCourseChannel  Whether a person whose holding of it expires or is revoked is removed from the chat channel of the course that grants it, where the course has one; while false, that channel removes nobody.
     * @param  RoleLevels  $levels  The level it carries in each area, as a role does; none in every area for a certification that carries nothing. Only a system admin sets it.
     * @param  list<Permission>  $permissionsApart  The permissions that stand apart from the levels that it carries by name, in the catalogue's order.
     * @param  ?GivenWithin  $permissionsWithin  Where the permissions it carries reach: everywhere, the area it is managed from, or each course whose instructor certification it is. Null for a reach stored under a name the system no longer knows, which gives nothing until a system admin sets it again.
     * @param  ?\DateTimeInterface  $retiredAt  When it was deleted; null while it is offered. A deleted certification takes no change and is granted to nobody, and its holdings are kept.
     * @param  \DateTimeInterface  $createdAt  When it was defined.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  list<DocumentSummary>  $documents  The documents it carries that the caller may read, in the order they are shown; every one to whoever manages the certification, since they set the list (CNT-7, CNT-2). A holder finds them on its card while it can still be theirs.
     * @param  list<Requirement>  $requirements  What a person must have before it is granted to them, in the order shown: an agreement signed, an ID check on record, or a credential; empty for none.
     * @param  ?CertificationRequiredBy  $requiredBy  The tools, the areas and the courses that require it, those the caller may see. Given by the read alone.
     * @param  ?list<CourseSummary>  $instructorCourses  The courses not retired whose instructor certification it is (CERT-11), by name. Given by the read alone, and only to a caller who holds the permission to read or to manage every course, as a course gives its own instructor certification; null for anyone else, and in every write's answer.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
        public ?AreaSummary $area,
        public ?int $validityDays,
        #[Format(StringFormat::Date)] public ?string $validityAppliesFrom,
        public int $renewalOpensDays,
        public int $renewableDaysAfterExpiry,
        /** @var list<RenewalMethod> The ways it may be renewed; empty where it is earned again from the start each time. */
        public array $renewalMethods,
        public ?CourseSummary $course,
        public ?CourseSummary $refresherCourse,
        public bool $grantedByHand,
        public bool $requiresIdCheck,
        public bool $removesFromCourseChannel,
        public RoleLevels $levels,
        /** @var list<Permission> The permissions that stand apart from the levels that it carries by name, in the catalogue's order. */
        public array $permissionsApart,
        public ?GivenWithin $permissionsWithin,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        public array $documents,
        public array $requirements,
        /** @var CertificationRequiredBy The tools, the areas and the courses that require it, those the caller may see. Given by the read alone. */
        #[ReadAlone] #[Derived] public ?CertificationRequiredBy $requiredBy = null,
        /** @var ?list<CourseSummary> The courses not retired whose instructor certification it is (CERT-11), by name. Given by the read alone, and only to a caller who holds the permission to read or to manage every course, as a course gives its own instructor certification; null for anyone else, and in every write's answer. */
        #[ReadAlone] #[Derived] public ?array $instructorCourses = null,
    ) {}

    /**
     * The answer for a certification.
     *
     * @param  CertificationRecord  $certification  The certification, saved.
     * @param  AreaLevels  $levels  The level it carries in each area.
     * @param  list<Permission>  $permissionsApart  The permissions apart it carries.
     * @param  ?GivenWithin  $permissionsWithin  Where they reach; null for a reach the system no longer knows.
     * @param  list<DocumentSummary>  $documents  The documents it carries, in order.
     * @param  list<Requirement>  $requirements  What a person must have before it is granted to them, in order.
     * @param  ?CertificationRequiredBy  $requiredBy  What requires it; null for a row.
     * @param  ?list<CourseSummary>  $instructorCourses  The courses whose instructors hold it; null for a row, a write, and a caller who does not read every course.
     */
    public static function of(CertificationRecord $certification, AreaLevels $levels, array $permissionsApart, ?GivenWithin $permissionsWithin, array $documents, array $requirements, ?CertificationRequiredBy $requiredBy = null, ?array $instructorCourses = null): self
    {
        return new self(
            $certification->publicId(),
            $certification->name,
            $certification->description,
            AreaSummary::of($certification->area_id === null ? null : $certification->area),
            $certification->validity_days,
            $certification->validity_applies_from,
            $certification->renewal_opens_days,
            $certification->renewable_days_after_expiry,
            $certification->renewalMethods(),
            CourseSummary::of($certification->course_id === null ? null : $certification->course),
            CourseSummary::of($certification->refresher_course_id === null ? null : $certification->refresherCourse),
            $certification->granted_by_hand,
            $certification->requires_id_check === true,
            $certification->removes_from_course_channel === true,
            RoleLevels::of($levels),
            $permissionsApart,
            $permissionsWithin,
            $certification->retired_at,
            $certification->created_at,
            $certification->updated_at,
            $documents,
            $requirements,
            $requiredBy,
            $instructorCourses,
        );
    }
}
