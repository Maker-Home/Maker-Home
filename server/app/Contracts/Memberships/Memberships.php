<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Enums\Memberships\AssignmentKind;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;

/**
 * Writing memberships (docs/design.md MEM-6, MEM-8, MEM-11, MIG-14, MIG-25): the one way a membership is
 * opened, given a paid span, paused or resumed. Each write is audited and runs in a transaction of its
 * own, or in the caller's.
 *
 * One biller per membership: while the import source bills a membership, its dates are written here only
 * by the import, run as an import, and by an admin's assignment; every other writer is refused with
 * `inChargeElsewhere`, and the import is refused the same way on a membership this system bills. The
 * guard is on the unattended path and has no override. A membership of the import source is opened only
 * by the import. A write about a person merged into another throws {@see RecordGone}.
 */
interface Memberships
{
    /**
     * Open a membership with no paid span yet, so pending until one is recorded.
     *
     * @param  NewMembership  $facts  Who holds it, the plan, who pays, the household and who bills it.
     * @return Membership|Refusal A refusal with code `stillDependedOn` when a household is given on a plan
     *                            for one person, or the household is larger than the plan covers, or
     *                            the holder is not in it; `inChargeElsewhere` when a membership the
     *                            import source bills is opened by anything but the import.
     *
     * @throws RecordGone When a person named was merged into another.
     */
    public function open(NewMembership $facts): Membership|Refusal;

    /**
     * Assign a membership without charge (MEM-11): opened and given one span from today, to its end
     * where one is set, with the kind, the reason and who assigned it. `membership.started` is announced.
     * On a plan that needs approval the admin's assignment is that approval.
     *
     * @param  Person  $holder  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  AssignmentKind  $kind  Sponsored, scholarship or volunteer.
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  ?string  $endsOn  The last day it runs, `Y-m-d`, today or later; null for no end.
     * @param  Person  $by  The admin who assigns it.
     * @return Membership|Refusal A refusal with code `malformed` naming `endsOn` when it is before today.
     *
     * @throws RecordGone When either person was merged into another.
     */
    public function assign(Person $holder, Plan $plan, AssignmentKind $kind, string $reason, ?string $endsOn, Person $by): Membership|Refusal;

    /**
     * Record a paid span.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  Its first day, `Y-m-d`.
     * @param  ?string  $paidThrough  Its last paid day, on or after the first; null for no end.
     * @param  MembershipWriter  $writer  What records it: the import, an assignment or a payment.
     * @return MembershipPeriod|Refusal A refusal: `inChargeElsewhere` from the biller guard, or `malformed`
     *                                  when the last day is before the first.
     */
    public function recordPeriod(Membership $membership, string $startsOn, ?string $paidThrough, MembershipWriter $writer): MembershipPeriod|Refusal;

    /**
     * Pause a membership from a day, until a day it resumes on or until it is resumed on request.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  The first day paused, `Y-m-d`.
     * @param  ?string  $resumesOn  The first day not paused, after the first; null to hold until resumed.
     * @param  string  $reason  Why.
     * @param  ?Person  $by  Who asked; null for a pause the import brings.
     * @param  MembershipWriter  $writer  What writes it: a pause asked for here, or the import.
     * @return MembershipPause|Refusal A refusal: `inChargeElsewhere` from the biller guard, or `malformed`
     *                                 when it resumes before it starts.
     */
    public function pause(Membership $membership, string $startsOn, ?string $resumesOn, string $reason, ?Person $by, MembershipWriter $writer = MembershipWriter::Pause): MembershipPause|Refusal;

    /**
     * Resume a paused membership on a day: the day given becomes the pause's first day not paused. A
     * pause that already resumes on or before that day is left as it is.
     *
     * @param  MembershipPause  $pause  The pause.
     * @param  string  $resumesOn  The first day not paused, `Y-m-d`; not before the pause starts.
     * @param  MembershipWriter  $writer  What writes it: a resumption asked for here, or the import.
     * @return true|Refusal A refusal: `inChargeElsewhere` from the biller guard, or `malformed` when the day
     *                      is before the pause starts.
     */
    public function resume(MembershipPause $pause, string $resumesOn, MembershipWriter $writer = MembershipWriter::Pause): true|Refusal;

    /**
     * A membership by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Membership;
}
