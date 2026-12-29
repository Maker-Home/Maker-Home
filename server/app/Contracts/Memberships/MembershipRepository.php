<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;

/**
 * Writing memberships (MEM-6, MEM-9, MEM-11, MIG-14, MIG-25): the one way a membership
 * is opened, given a paid span, a paid span corrected, ended early, canceled and kept, ended by the import or
 * handed to another biller. Each write is audited and runs in a transaction of its own, or in the caller's. A paid
 * span is never changed once recorded: a span that ends earlier than recorded is given a correction, and is
 * read by its latest one.
 *
 * One biller per membership: while the import source bills a membership, its dates are written here only
 * by the import, run as an import; every other writer is refused with `inChargeElsewhere`, and the import
 * is refused the same way on a membership this system bills. Every write an import run makes is the
 * import's, whatever writer it names. The guard reads who bills the membership as stored when the write
 * is made, and is on the unattended path with no override. A membership of the import source is opened
 * only by the import. A membership keeps the day its present biller took charge of it. A write about a
 * person merged into another throws {@see RecordGone}.
 */
interface MembershipRepository
{
    /**
     * Open a membership with no paid span yet, so pending until one is recorded.
     *
     * @param  NewMembership  $details  Who holds it, the plan, who pays, the household and who bills it.
     * @return Membership|Refusal A refusal with code `stillDependedOn` when a household is given on a plan
     *                            for one person, or the household is larger than the plan covers, or
     *                            the holder is not in it; `inChargeElsewhere` when a membership the
     *                            import source bills is opened by anything but the import.
     *
     * @throws RecordGone When a person named was merged into another.
     */
    public function create(NewMembership $details): Membership|Refusal;

    /**
     * Assign a sponsored membership (MEM-11): without charge, opened and given one span from today,
     * to its end where one is set, with the reason and who assigned it. It is never invoiced and does not
     * renew. `membership.started` is announced. On a plan that needs approval the admin's assignment is
     * that approval. On a family plan it covers the holder's household, and is refused where the household
     * holds more people than the plan covers. A holder who has never signed in is sent the link that sets
     * up their sign-in (API-13).
     *
     * @param  Person  $holder  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  ?string  $endsOn  The last day it runs, `Y-m-d`, today or later; null for no end.
     * @param  ActedBy  $by  The admin or the integration key who assigns it.
     * @return Membership|Refusal A refusal: `invalidArgument` naming `endsOn` when it is before today;
     *                            `alreadyMember` where a membership that covers the holder is pending,
     *                            good or in grace (MEM-4); or `stillDependedOn` on a family plan that
     *                            covers fewer people than the holder's household holds, naming both
     *                            counts.
     *
     * @throws RecordGone When either person was merged into another.
     */
    public function assign(Person $holder, Plan $plan, string $reason, ?string $endsOn, ActedBy $by): Membership|Refusal;

    /**
     * Assign a membership to be paid (MEM-11): opened with no paid span, so pending, and its first
     * term invoiced to whoever pays for the holder, from today at the plan's price and due today, with the
     * payer's credit spent on it and nothing charged. The payer is told of the invoice. Once the term is
     * paid in full its span is recorded and its first day becomes the billing day, as for every term;
     * until then the membership is pending. It holds no reason and no assigner: the audit trail says who
     * assigned it. The refusals and the set-up link are those of {@see assign()}. Nothing is written when
     * anything refuses.
     *
     * @param  Person  $holder  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  ActedBy  $by  The admin or the integration key who assigns it.
     * @return Membership|Refusal A refusal with code `alreadyMember` or `stillDependedOn`, as for
     *                            {@see assign()}, or what the price quote and the ledger refuse:
     *                            `priceUnavailable` where the term cannot be priced now, or
     *                            `currencyRefused` for a plan in another currency than the
     *                            organization's.
     *
     * @throws RecordGone When either person was merged into another.
     */
    public function assignToPay(Person $holder, Plan $plan, ActedBy $by): Membership|Refusal;

    /**
     * End a membership before the end it has (MEM-9, MEM-11), one an admin assigned or one paid
     * for and billed here: its last day moves to the day given, and the admin's reason is kept beside
     * it, for admins only. A wrong assignment is ended so and assigned again. No money moves: a refund
     * is an act of its own (PAY-10). A term the end falls inside is billed up to it, nothing renews after
     * it, and a hold on its renewal ends with it. With no day it ends at once: its last day is yesterday, so it stands ended
     * today. An end that comes true today or before is announced as `membership.ended` in the same
     * change; a later one is announced by the daily job when its day comes, once either way. Ending it
     * again on the same day with the same reason changes nothing, and so does ending it at once again
     * once its end has come: it is answered as it stands.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?string  $endsOn  Its new last day, `Y-m-d`, from yesterday on and no later than the end
     *                           it has; null for yesterday.
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  ActedBy  $by  The admin or the integration key who ends it.
     * @return Membership|Refusal A refusal: `invalidArgument` naming `endsOn` for a day before yesterday,
     *                            `endOnlyEarlier` for a day after the end it has or any day for one that
     *                            has ended already, or `inChargeElsewhere` from the biller guard.
     *
     * @throws RecordGone When the holder or the admin was merged into another, or the membership was
     *                    moved to another person meanwhile.
     */
    public function end(Membership $membership, ?string $endsOn, string $reason, ActedBy $by): Membership|Refusal;

    /**
     * Cancel a membership (MEM-9): it runs to the later of its last paid day and today, and then ends. Nothing
     * more is charged for it: a term not paid in full stops being collected, and the ledger's own part voids
     * what is left of it once the cancellation cannot be taken back any more (MEM-6). No money moves here, and a
     * refund is an act of its own. Who canceled it is kept beside the moment. `membership.canceled` is
     * announced with its last day, and every adult on the plan is told. One canceled already is answered as
     * it stands, and nothing is written or told again.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ActedBy  $by  Who cancels it: its payer, an admin acting for them, or an integration key.
     * @return Membership|Refusal A refusal: `inChargeElsewhere` from the biller guard, `membershipEnded` for
     *                            one that has ended, or `notRenewing` for one an admin assigned, which
     *                            renews by itself never and is ended instead.
     *
     * @throws RecordGone When the holder or the person canceling was merged into another, or the membership
     *                    was moved to another person meanwhile.
     */
    public function cancel(Membership $membership, ActedBy $by): Membership|Refusal;

    /**
     * Cancel a membership whose first term waits for a program (MEM-24, MEM-9): it is canceled and ends at once, its
     * last day yesterday, with who canceled it kept beside the moment. `membership.canceled` is announced with its
     * last day, then its end, and every adult on the plan is told by the notice of a cancel before the start. The
     * first term's payment is given back by the caller, in the same transaction.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  string  $reason  Why it ends, kept as its end's reason.
     * @param  ActedBy  $by  Who cancels it: its payer, an admin acting for them, or an integration key.
     * @return Membership|Refusal As {@see end()} refuses, and `inChargeElsewhere` from the biller guard.
     *
     * @throws RecordGone When the holder or the person canceling was merged into another, or the membership
     *                    was moved to another person meanwhile.
     */
    public function cancelBeforeStart(Membership $membership, string $reason, ActedBy $by): Membership|Refusal;

    /**
     * Take a cancellation back (MEM-9), until the membership's last day has passed: it renews again as it
     * did, and a term the cancellation stopped collecting is collected again. No hook is announced, and every
     * adult on the plan is told. One not canceled is answered as it stands.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ActedBy  $by  Who takes it back: its payer, an admin acting for them, or an integration key.
     * @return Membership|Refusal A refusal: `inChargeElsewhere` from the biller guard, or `membershipEnded`
     *                            for one that has ended.
     *
     * @throws RecordGone When the holder or the person was merged into another, or the membership was moved
     *                    to another person meanwhile.
     */
    public function reactivate(Membership $membership, ActedBy $by): Membership|Refusal;

    /**
     * End a membership the import source bills, for the import alone (MIG-3, MIG-25): the source has
     * switched it off, so its last day is set to the day given, or kept where it already ends earlier. It
     * then reads ended from the day after, and never in grace. Announced to nobody, since an import writes
     * no hooks (MIG-22). The spans that read later are the caller's to correct, through
     * {@see correctPeriod()}.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $endsOn  Its last day, `Y-m-d`, before today.
     * @return Membership|Refusal The membership as stored after the change; a refusal: `inChargeElsewhere`
     *                            from the biller guard on a membership this system bills, or `invalidArgument`
     *                            naming `endsOn` for a day that is not before today.
     *
     * @throws \LogicException When it is called outside an import run.
     */
    public function endFromImport(Membership $membership, string $endsOn): Membership|Refusal;

    /**
     * Record a paid span.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  Its first day, `Y-m-d`.
     * @param  ?string  $paidThrough  Its last paid day, on or after the first; null for no end.
     * @param  MembershipWriter  $writer  What records it: the import, an assignment or a payment; an import run's write is the import's.
     * @param  ?PeriodSource  $source  What the import worked the span out from, the source's paid invoices or
     *                                 the payment company's record of a subscription's payments (R494); null
     *                                 for the writer's own mark, as the span the import saw itself is.
     * @return MembershipPeriod|Refusal A refusal: `inChargeElsewhere` from the biller guard, or `invalidArgument`
     *                                  when the last day is before the first.
     *
     * @throws \LogicException When a source is named by any writer but the import, or is not one the import works out.
     */
    public function recordPeriod(Membership $membership, string $startsOn, ?string $paidThrough, MembershipWriter $writer, ?PeriodSource $source = null): MembershipPeriod|Refusal;

    /**
     * Correct a paid span that ends earlier than recorded: a correction of its own names the span and the
     * day it now ends, and the span is read by its latest correction from then on. A correction to the day
     * before its first day withdraws the span: it covers no day, and every reader passes it by as if it were
     * not recorded. The span's own row is never changed.
     *
     * @param  MembershipPeriod  $period  The span.
     * @param  string  $paidThrough  The day it now ends, `Y-m-d`: no earlier than the day before its first
     *                               day, and before the day it ends as read now.
     * @param  MembershipWriter  $writer  What corrects it: the import or a payment's refund; an import run's write is the import's.
     * @return MembershipPeriodCorrection|Refusal A refusal: `inChargeElsewhere` from the biller guard, or
     *                                            `invalidArgument` when the day is before the day before the
     *                                            span's first day or not before the day it ends now.
     */
    public function correctPeriod(MembershipPeriod $period, string $paidThrough, MembershipWriter $writer): MembershipPeriodCorrection|Refusal;

    /**
     * The last paid day of a span as read now: its latest correction's, else its own.
     *
     * @param  MembershipPeriod  $period  The span.
     * @return ?string The day, `Y-m-d`; null for a span with no end that was never corrected.
     */
    public function getPaidThrough(MembershipPeriod $period): ?string;

    /**
     * The last paid day of each of some spans as read now, by the span's row key, in one read however many
     * there are: each as {@see getPaidThrough()} answers it.
     *
     * @param  list<MembershipPeriod>  $periods  The spans.
     * @return array<int, ?string> Each day, `Y-m-d`; null for a span with no end that was never corrected.
     */
    public function getPaidThroughByPeriod(array $periods): array;

    /**
     * Hand a membership to another biller (MIG-14): the one place who bills a membership changes, with
     * today as the day the new biller took charge (MIG-14). The step that hands a membership over calls
     * it, and stopping the renewal at the other system is that step's. The reason an admin gives is kept
     * with the biller, and a change with none keeps none. Handing it to the biller it has already changes
     * nothing, its reason included.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  ?string  $reason  Why, as the admin wrote it; null for none.
     */
    public function changeBiller(Membership $membership, MembershipBiller $to, ?string $reason = null): true;

    /**
     * A membership by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Membership;
}
