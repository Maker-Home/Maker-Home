<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Events\EventAccess;
use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;

/**
 * A course, as the API gives it (docs/design.md EVT-1, EVT-5, AGE-4, R570): what is taught. Its name, its
 * description and its categories, who can come and whether the waiver is asked hold for every class of
 * it, read from here. Each usual arrangement is null where the course gives none, and zero where it is
 * free; a class made from the course takes them as its own, and a later change of them changes no class.
 */
final readonly class Course
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  What it is called.
     * @param  string  $description  Its description: plain text, every line ended by a line feed, shown as
     *                               text and never as markup.
     * @param  ?Money  $memberPrice  The default price for a member, before tax and any discount; null for
     *                               no default.
     * @param  ?Money  $nonmemberPrice  The default price for a nonmember, before tax and any discount; null
     *                                  for no default.
     * @param  ?Money  $materialsFee  The default materials fee; null for no default.
     * @param  ?int  $lengthSeconds  The default length of a meeting, in seconds; null for no default.
     * @param  ?int  $seats  The default number of seats, counting the people who attend and never an
     *                       instructor; null for no default.
     * @param  EventAccess  $access  What a class's registrations open: a usual arrangement, always given, which a class takes when it is made.
     * @param  list<CalendarNamed>  $categories  The categories every class of it is listed under, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come to every class of it.
     * @param  bool  $waiverAsked  Whether every class of it asks the liability waiver.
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
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}
}
