<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventState;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Http\Resources\EventListings\EventListing;
use App\Http\Resources\InstructorPay\EventPayArrangement;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Support\Contract\Derived;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An event as the admins who run events read it (docs/design.md EVT-1, EVT-15, EVT-26, EVT-29, ADM-1): what
 * the calendar answers for it, and where it stands, its online link, when it was made, the first event of
 * its run, how it recurs and the day that run ends, when a class recorded what it ran at, and what its registrations open. A private event and a draft are
 * read here alone. To a caller who may read its roster, its attendance is told as the calendar tells it,
 * and whether they may take it. To a caller who sees money, how its instructors are paid and each one's
 * share (INS-3). Where it is posted, given by its read and its writes, and not by a row of a list
 * (EVT-13, EVT-38). To a caller who reads the tax table, which of a general event's lines are set apart in
 * a tax class of their own (PAY-67).
 */
final readonly class ManagedEvent
{
    /**
     * @param  CalendarEvent  $event  The event as the calendar answers it.
     * @param  EventState  $state  Where it stands, worked out from its moments.
     * @param  bool  $private  Whether it is a private use of an area, canceled or not.
     * @param  ?string  $onlineLink  The link of an online event; null for any other.
     * @param  ?int  $lengthSeconds  How long a meeting of it lasts where its end is not given, a class's its course's; null for none.
     * @param  ?\DateTimeInterface  $recordedAt  When a class that is over or canceled recorded what it ran at from its course, which it answers from then on; null while it follows its course, and for a general event.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $publishedAt  When it was published; null for none.
     * @param  ?PublicId  $firstOfRunId  The first event of its run, for a repeat; null for any other.
     * @param  ?string  $runEndsOn  For an event of a run, the day its last event that is not canceled starts, `Y-m-d` where the organization is; null for an event of no run.
     * @param  ?EventRecurrence  $recurrence  How its run recurs, in the calendar standard's terms, as the run's first event keeps it; null for an event of no run, or of a run made before its rule was kept.
     * @param  EventAccess  $access  What its registrations let their holders into, as an admin set it.
     * @param  bool  $waitlistModeOwn  Whether it states how its waiting list works itself; false where it follows the organization's default.
     * @param  list<PublicId>  $instructorsNotCertified  Its instructors whose holding of its course's instructor certification does not count now, expired, lapsed, revoked or ended, by name: the class keeps them (CERT-11). Empty for an event of no course, and for one all of whose instructors hold it.
     * @param  ?bool  $mayTakeAttendance  Whether the caller may take its attendance now, as the calendar answers it to a person: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that takes every event's; false for a key. Left out for a caller who may not read its roster.
     * @param  ?bool  $maySubmitAttendance  Whether the caller may submit its attendance now (`submitEventAttendance`), as the calendar answers it to a person; false for a key. Left out for a caller who may not read its roster.
     * @param  ?EventPayArrangement  $payArrangement  How its instructors are paid, as in force, with each one's share, and once its attendance is submitted as it was then; given only to a caller who holds the permission to read the pay of instructors or to set it.
     * @param  ?list<EventListing>  $listings  Where it is posted, one for each place it has, by the place's name: until it is published every place an event can be posted to now, each not posted yet; once published those of its run, written for each place in use as it is published, moments after it. A repeat answers its run's. Given by the read alone.
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The lines of a general event set apart in a tax class of their own (PAY-67), its seat (`classSeat`) before its materials fee (`materialsFee`); empty where neither is, and null for a class, whose lines its course sets apart. Given only to a caller who holds the permission to read the tax table or to manage it.
     */
    public function __construct(
        public CalendarEvent $event,
        #[Derived] public EventState $state,
        public bool $private,
        public ?string $onlineLink,
        public ?int $lengthSeconds,
        public ?\DateTimeInterface $recordedAt,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $publishedAt,
        public ?PublicId $firstOfRunId,
        #[Derived] public ?string $runEndsOn,
        public ?EventRecurrence $recurrence,
        public EventAccess $access,
        public bool $waitlistModeOwn,
        #[Derived] public array $instructorsNotCertified,
        #[MayBeLeftOut] #[Derived] public ?bool $mayTakeAttendance = null,
        #[MayBeLeftOut] #[Derived] public ?bool $maySubmitAttendance = null,
        #[ShownWith(Permission::MoneyInstructorEarningView, Permission::MoneyPayArrangementEdit)] public ?EventPayArrangement $payArrangement = null,
        /** @var list<EventListing> Where it is posted, one for each place it has, by the place's name: until it is published every place an event can be posted to now, each not posted yet; once published those of its run, written for each place in use as it is published, moments after it. A repeat answers its run's. Given by the read alone. */
        #[ReadAlone] public ?array $listings = null,
        /** @var ?list<LineTypeTaxClass> The lines of a general event set apart in a tax class of their own (PAY-67), its seat (`classSeat`) before its materials fee (`materialsFee`); empty where neither is, and null for a class, whose lines its course sets apart. Given only to a caller who holds the permission to read the tax table or to manage it. */
        #[ShownWith(Permission::MoneyTaxTableView, Permission::MoneyTaxClassEdit)] public ?array $taxClasses = null,
    ) {}
}
