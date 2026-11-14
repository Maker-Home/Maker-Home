<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\Standing;
use App\Enums\WorkingTable;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * Announces the changes of standing that the dates make true (docs/design.md MEM-6, section 6.3, R66,
 * R67): a membership started, entered grace, lapsed, was paused or resumed, or reached its end. It
 * decides nothing: each change is the difference between the standing one day and the day before, as
 * {@see MembershipFacts} derives both, and the standing itself is never stored. A start is the
 * membership's own beginning, whatever a standing condition still holds the person at: when a signature
 * lifts that hold, `agreement.signed` is what is announced.
 *
 * A run finds every change from each membership's starting point to today, however long ago that is, so
 * no change is lost to days the job did not run. It reads only the days a change can fall on
 * ({@see MembershipFacts::boundaryDays()}), never a window of recent days. The starting point is the
 * later of the day the membership was made and the day its present biller took charge of it, so history
 * brought in, and the days another system was in charge, are never announced (MIG-23, R66). A
 * membership the import source bills is left to that system (MIG-25). A suspension has hooks of its
 * own, from the people part, and is not read here.
 *
 * Each change is announced once: the claim is a row of the working table `membership_announcements`,
 * written in the transaction that announces it, keyed by the membership, the hook and what the change
 * follows from, never by the day it fell on, which a later fact can move: a start and an end follow from
 * the membership itself, grace and a lapse from the paid-through day they come after, a pause and its
 * resumption from the pause's first day. So a grace period changed after a lapse was announced does not
 * announce it again, and one shortened so the lapse falls on a day already passed still announces it.
 * A resumption that lands in grace or in a lapse, because the pause ran past the paid-through day,
 * announces that grace or that lapse too, on the day it resumed, claimed as any other is. Each hook says
 * whether the holder was still a member that day through another membership (INT-7).
 *
 * A membership whose changes cannot be announced is logged as an error and the run carries on with the
 * rest; the next run tries it again.
 */
final readonly class MembershipAnnouncements
{
    /** How many memberships a run reads at once. */
    private const int CHUNK = 200;

    /** What a start and an end follow from: the membership, once. */
    private const string FOLLOWS_MEMBERSHIP = 'membership';

    /** How a claim made before claims were keyed by what a change follows from began its key. */
    private const string OLD_KEY_PREFIX = 'day:';

    /**
     * @param  ConnectionInterface  $database  The transaction of each announcement.
     * @param  WorkingStore  $store  Writes the claims.
     * @param  HookAnnouncer  $hooks  Announces.
     * @param  StandingService  $standings  The facts of each membership, and the holder's other standing.
     * @param  MembershipDays  $days  Today, and the day a membership was made.
     * @param  LoggerInterface  $log  Where a membership that fails is reported.
     */
    public function __construct(
        private ConnectionInterface $database,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private StandingService $standings,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Announce a change unless it was announced already.
     *
     * @param  Membership  $membership  The membership.
     * @param  HookName  $hook  The change.
     * @param  string  $day  The day it came true, `Y-m-d`.
     * @param  string  $follows  What it follows from, which keys the claim.
     * @param  Person  $holder  The holder, whom the hook names.
     * @return bool Whether it was announced now.
     */
    public function announceOnce(Membership $membership, HookName $hook, string $day, string $follows, Person $holder): bool
    {
        return $this->database->transaction(function () use ($membership, $hook, $day, $follows, $holder): bool {
            $claimed = $this->store->write(WorkingTable::MembershipAnnouncements, static fn (Builder $table): int => $table->insertOrIgnore([
                'membership_id' => $membership->id,
                'hook' => $hook->value,
                'follows' => $follows,
                'on_day' => $day,
            ]));
            if ($claimed !== 1) {
                return false;
            }
            $this->hooks->announce($hook, [
                'membershipId' => $membership->public_id,
                'personId' => $holder->public_id,
                'onDay' => $day,
                'memberThroughAnother' => $this->standings->memberOnThroughAnother($holder, $day, $membership),
            ]);

            return true;
        });
    }

    /**
     * Announce the start of a membership, once.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The day it started, `Y-m-d`.
     * @param  Person  $holder  The holder.
     * @return bool Whether it was announced now.
     */
    public function announceStart(Membership $membership, string $day, Person $holder): bool
    {
        return $this->announceOnce($membership, HookName::MembershipStarted, $day, self::FOLLOWS_MEMBERSHIP, $holder);
    }

    /**
     * Announce the end of a membership, once: the end an admin made, which the job then does not
     * announce again.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The first day it stood ended, `Y-m-d`.
     * @param  Person  $holder  The holder.
     * @return bool Whether it was announced now.
     */
    public function announceEnd(Membership $membership, string $day, Person $holder): bool
    {
        return $this->announceOnce($membership, HookName::MembershipEnded, $day, self::FOLLOWS_MEMBERSHIP, $holder);
    }

    /**
     * Announce every change of standing not announced yet, from each membership's starting point to today.
     *
     * @return int How many were announced now.
     */
    public function announceChanges(): int
    {
        $today = $this->days->today();
        $announced = 0;
        Membership::query()->where('billed_by', MembershipBiller::Here->value)->chunkById(self::CHUNK, function (Collection $chunk) use ($today, &$announced): void {
            /** @var list<Membership> $memberships */
            $memberships = array_values($chunk->all());
            $facts = $this->standings->factsOf($memberships);
            $holders = Person::query()->whereIn('id', array_map(static fn (Membership $membership): int => $membership->person_id, $memberships))->get()->keyBy('id');
            foreach ($memberships as $membership) {
                /** @var Person $holder */
                $holder = $holders[$membership->person_id];
                try {
                    $announced += $this->announceFor($membership, $facts[$membership->id], $holder, $today);
                } catch (\Throwable $failure) {
                    $this->log->error('A membership\'s changes of standing could not be announced', ['membershipId' => $membership->public_id, 'exception' => $failure]);
                }
            }
        });

        return $announced;
    }

    /**
     * Give each claim kept under its day (`day:<day>`, as claims were keyed before they were keyed by what
     * a change follows from) the key the job now makes for that change, from the membership's facts as
     * they stand: the membership for a start and an end, the paid-through day the claim's day followed for
     * grace and a lapse, and the first day of the pause that covers the claim's day, or that ends at it
     * for a resumption. So the first run after the change of keys announces none of those changes again.
     * A claim the facts no longer explain, or whose new key another claim of the same change already has,
     * is left as it is and matches nothing, which is right: the job announces what the facts now say.
     * Run once, by the migration that changes the keys; running it again changes nothing.
     *
     * @return int How many claims were given a new key.
     */
    public function rekeyOldClaims(): int
    {
        /** @var list<object{membership_id: int, hook: string, follows: string, on_day: string}> $claims */
        $claims = $this->store->table(WorkingTable::MembershipAnnouncements)->where('follows', 'like', self::OLD_KEY_PREFIX.'%')
            ->orderBy('membership_id')->orderBy('on_day')->get(['membership_id', 'hook', 'follows', 'on_day'])->all();
        if ($claims === []) {
            return 0;
        }
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereIn('id', array_values(array_unique(array_map(static fn (object $claim): int => (int) $claim->membership_id, $claims))))->get()->all());
        $facts = $this->standings->factsOf($memberships);
        $rekeyed = 0;
        foreach ($claims as $claim) {
            $hook = HookName::tryFrom($claim->hook);
            $membershipFacts = $facts[(int) $claim->membership_id] ?? null;
            $day = substr((string) $claim->on_day, 0, 10);
            $follows = $hook === null || $membershipFacts === null ? null : self::followsIfKnown($hook, $membershipFacts, $day, MembershipFacts::addDays($day, -1));
            if ($follows === null) {
                continue;
            }
            $rekeyed += $this->store->write(WorkingTable::MembershipAnnouncements, static fn (Builder $table): int => $table
                ->where('membership_id', $claim->membership_id)->where('hook', $claim->hook)->where('follows', $claim->follows)
                ->whereNotExists(static fn (Builder $taken): Builder => $taken->selectRaw('1')->from(WorkingTable::MembershipAnnouncements->value, 'taken')
                    ->where('taken.membership_id', $claim->membership_id)->where('taken.hook', $claim->hook)->where('taken.follows', $follows))
                ->update(['follows' => $follows]));
        }

        return $rekeyed;
    }

    /**
     * The hook a change of standing from one day to the next announces, if any.
     *
     * @param  Standing  $before  The standing the day before.
     * @param  Standing  $after  The standing on the day.
     */
    public static function transition(Standing $before, Standing $after): ?HookName
    {
        return match (true) {
            $before === $after => null,
            $before === Standing::Paused && in_array($after, [Standing::Good, Standing::Grace, Standing::Lapsed], true) => HookName::MembershipResumed,
            $after === Standing::Paused => HookName::MembershipPaused,
            $after === Standing::Ended && $before !== Standing::Pending => HookName::MembershipEnded,
            $before === Standing::Pending && $after->isMember() => HookName::MembershipStarted,
            $before === Standing::Good && $after === Standing::Grace => HookName::MembershipGraceStarted,
            $before->isMember() && $after === Standing::Lapsed => HookName::MembershipLapsed,
            default => null,
        };
    }

    /**
     * Announce one membership's changes from its starting point to today.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipFacts  $facts  Its facts.
     * @param  Person  $holder  Its holder.
     * @param  string  $today  Today, `Y-m-d`.
     * @return int How many were announced now.
     */
    private function announceFor(Membership $membership, MembershipFacts $facts, Person $holder, string $today): int
    {
        $from = max($this->days->dayOf($membership->created_at), $membership->biller_since);
        $announced = 0;
        foreach ($facts->boundaryDays() as $day) {
            if ($day < $from || $day > $today) {
                continue;
            }
            $before = MembershipFacts::addDays($day, -1);
            $after = $facts->standingOn($day, false);
            $hook = self::transition($facts->standingOn($before, false), $after);
            if ($hook === null) {
                continue;
            }
            // A pause that ran past the paid-through day resumes into grace, or into a lapse: that began too.
            $hooks = $hook === HookName::MembershipResumed ? array_filter([$hook, self::transition(Standing::Good, $after)]) : [$hook];
            foreach ($hooks as $each) {
                if ($this->announceOnce($membership, $each, $day, self::follows($each, $facts, $day, $before), $holder)) {
                    $announced++;
                }
            }
        }

        return $announced;
    }

    /**
     * What a change follows from, which keys its claim: the membership for a start and an end, the
     * paid-through day for grace and a lapse, and the pause's first day for a pause and its resumption.
     *
     * @param  HookName  $hook  The change.
     * @param  MembershipFacts  $facts  The membership's facts.
     * @param  string  $day  The day it fell on, `Y-m-d`.
     * @param  string  $before  The day before, `Y-m-d`.
     *
     * @throws \LogicException For a hook this job does not announce, or a change whose fact is missing.
     */
    private static function follows(HookName $hook, MembershipFacts $facts, string $day, string $before): string
    {
        return self::followsIfKnown($hook, $facts, $day, $before)
            ?? throw new \LogicException("A change of {$hook->value} on {$day} follows from no fact the job keys a claim by.");
    }

    /**
     * What a change follows from, as {@see follows()} gives it; null for a hook this job does not
     * announce, or where the fact it follows from is not among the membership's facts.
     *
     * @param  HookName  $hook  The change.
     * @param  MembershipFacts  $facts  The membership's facts.
     * @param  string  $day  The day it fell on, `Y-m-d`.
     * @param  string  $before  The day before, `Y-m-d`.
     */
    private static function followsIfKnown(HookName $hook, MembershipFacts $facts, string $day, string $before): ?string
    {
        $fact = match ($hook) {
            HookName::MembershipStarted, HookName::MembershipEnded => [null, self::FOLLOWS_MEMBERSHIP],
            HookName::MembershipGraceStarted, HookName::MembershipLapsed => ['paidThrough:', $facts->lastPaidBy($day)],
            HookName::MembershipPaused => ['pause:', $facts->pauseCovering($day)?->startsOn],
            HookName::MembershipResumed => ['pause:', $facts->pauseCovering($before)?->startsOn],
            default => [null, null],
        };

        return $fact[1] === null ? null : ($fact[0] ?? '').$fact[1];
    }
}
