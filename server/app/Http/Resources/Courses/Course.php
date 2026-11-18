<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Events\EventAccess;
use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;

/**
 * A course, as the API gives it (docs/design.md EVT-1, EVT-5, AGE-4, R570): what is taught. Its name, its
 * description and its categories, who can come, whether the waiver is asked, its prices, its materials fee,
 * the length of a meeting and its seats hold for every class of it, read from here, so a change holds for
 * those on the calendar at once. A price, the fee, the length or the seats are null where the course gives
 * none, and zero where it is free. What a class's registrations open is taken when the class is made.
 * Its certifications are three lists, always given, each of those the caller may see and not deleted, by
 * name: what completing a class of it grants, what it refreshes, and what a person must hold before
 * registering for a class of it (CERT-1, CERT-5). Its instructors are the people who hold the certification
 * it names for its teachers (CERT-11).
 */
final readonly class Course
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  What it is called.
     * @param  string  $description  Its description: plain text, every line ended by a line feed, shown as
     *                               text and never as markup.
     * @param  ?Money  $memberPrice  The price for a member at every class of it, before tax and any
     *                               discount; null for not set.
     * @param  ?Money  $nonmemberPrice  The price for a nonmember at every class of it, before tax and any
     *                                  discount; null for not set.
     * @param  ?Money  $materialsFee  The materials fee of every class of it; null for none.
     * @param  ?int  $lengthSeconds  The length of a meeting, in seconds, which a meeting of a class sent
     *                               with no end takes; null for not set.
     * @param  ?int  $seats  The seats of every class of it, counting the people who attend and never an
     *                       instructor; null for no limit.
     * @param  EventAccess  $access  What a class's registrations open: a usual arrangement, always given, which a class takes when it is made.
     * @param  list<CalendarNamed>  $categories  The categories every class of it is listed under, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come to every class of it.
     * @param  bool  $waiverAsked  Whether every class of it asks the liability waiver.
     * @param  list<CertificationSummary>  $grantedCertifications  The certifications completing a class of it grants, by name.
     * @param  list<CertificationSummary>  $refreshedCertifications  The certifications it refreshes, by name; set on each certification.
     * @param  list<CertificationSummary>  $requiredCertifications  The certifications a person must hold, current or due for renewal, before registering for a class of it, by name.
     * @param  ?CertificationSummary  $instructorCertification  The certification its instructors hold, made with its first instructor; null until then (CERT-11).
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired, and so offered to no new class; null
     *                                          while it is offered.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public ?int $seats,
        public EventAccess $access,
        public array $categories,
        public WhoCanCome $whoCanCome,
        public bool $waiverAsked,
        public array $grantedCertifications,
        public array $refreshedCertifications,
        public array $requiredCertifications,
        public ?CertificationSummary $instructorCertification,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}
}
