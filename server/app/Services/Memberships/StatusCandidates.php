<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who could stand so, in SQL (docs/design.md MEM-6, API-5, SEC-48): the people, and the memberships, that
 * a standing could hold for now, so that a list kept to a standing asks the one function that decides it
 * ({@see MembershipStatuses}) of these alone, {@see BATCH} at a time, before its page is cut. Each query
 * is a superset of those who stand so and never decides: standing is still derived when asked (P6).
 *
 * A person stands through the memberships that cover them: one of one person covers its holder, and one
 * that covers a household covers whoever has a place in it today. Good and grace need a membership with a
 * span paid to no earlier than today less a day more than the longest grace any plan has had, by the
 * span's own day or a correction of it, or a span with no end, or an admin's extension of its grace whose
 * last day is today or later (PAY-26). Pending, lapsed and ended need any membership. Suspended is the
 * people suspended now, whatever covers them, and no other standing holds for one of them.
 */
final readonly class StatusCandidates
{
    /** How many candidates the standing function is asked of at once. */
    public const int BATCH = 500;

    /**
     * The most statements one batch runs: reading its candidates, and deciding where they stand, which
     * reads their households, the memberships that cover them, those memberships' facts and the
     * conditions that hold a person at pending, and the suspensions, each once for the batch.
     */
    public const int BATCH_STATEMENTS = 20;

    /**
     * A span's paid day is late enough for good or grace today, in SQL with today bound to it: no earlier
     * than a day more than the longest grace any plan has had, or a plan's history of grace, before today,
     * so that no grace that ends part way through a day is missed.
     */
    private const string PAID_LATE_ENOUGH = 'paid_through >= ?::date - ((greatest(coalesce((select max(grace_period_seconds) from plans), 0), coalesce((select max(grace_period_seconds) from plan_grace_periods), 0)) + 86399) / 86400 + 1)::integer';

    /**
     * @param  MembershipDays  $days  The organization's day.
     * @param  GraceExtensionsTable  $extensions  Whether the extensions of grace are kept yet.
     * @param  SuspensionRepository  $suspensions  Who is suspended now.
     */
    public function __construct(
        private MembershipDays $days,
        private GraceExtensionsTable $extensions,
        private SuspensionRepository $suspensions,
    ) {}

    /**
     * The people a standing could hold for at a moment, who are not merged into another: those suspended
     * then for suspended, and for any other standing the people a membership of it could cover then who
     * are not suspended.
     *
     * @param  MembershipStatus  $status  The standing.
     * @param  \DateTimeImmutable  $now  The moment.
     * @return Builder<Person> Unordered.
     */
    public function people(MembershipStatus $status, \DateTimeImmutable $now): Builder
    {
        $people = Person::query()->whereNull('merged_into_person_id');
        if ($status === MembershipStatus::Suspended) {
            return $people->whereIn('id', $this->suspensions->querySuspendedPeopleAt($now));
        }
        $today = $this->days->dayOf($now);
        $holders = $this->memberships($status, $now)->select('person_id')->whereNull('household_id');
        $households = $this->memberships($status, $now)->select('household_id')->whereNotNull('household_id');
        $placed = HouseholdMember::query()->select('person_id')
            ->where('first_day', '<=', $today)
            ->where(static function (Builder $query) use ($today): void {
                $query->whereNull('last_day')->orWhere('last_day', '>=', $today);
            })
            ->whereIn('household_id', $households);

        return $people
            ->where(static function (Builder $query) use ($holders, $placed): void {
                $query->whereIn('id', $holders)->orWhereIn('id', $placed);
            })
            ->whereNotIn('id', $this->suspensions->querySuspendedPeopleAt($now));
    }

    /**
     * The memberships a standing could hold for at a moment: for good and grace, those with a span paid
     * late enough, a correction of one, or an extension of grace in force; for any other, every one.
     *
     * @param  MembershipStatus  $status  The standing.
     * @param  \DateTimeImmutable  $now  The moment.
     * @return Builder<Membership> Unordered.
     */
    public function memberships(MembershipStatus $status, \DateTimeImmutable $now): Builder
    {
        if (! in_array($status, [MembershipStatus::Good, MembershipStatus::Grace], true)) {
            return Membership::query();
        }
        $today = $this->days->dayOf($now);
        $extended = $this->extensions->isThere();

        return Membership::query()->where(static function (Builder $query) use ($today, $extended): void {
            $query->whereIn('id', MembershipPeriod::query()->select('membership_id')->where(static function (Builder $periods) use ($today): void {
                $periods->whereNull('paid_through')->orWhereRaw(self::PAID_LATE_ENOUGH, [$today]);
            }))
                ->orWhereIn('id', MembershipPeriod::query()->select('membership_id')->whereIn('id', MembershipPeriodCorrection::query()->select('membership_period_id')->whereRaw(self::PAID_LATE_ENOUGH, [$today])));
            if ($extended) {
                // An extension may hold a membership in grace past every plan's grace.
                $query->orWhereIn('id', GraceExtension::query()->select('membership_id')->where('until', '>=', $today));
            }
        });
    }
}
