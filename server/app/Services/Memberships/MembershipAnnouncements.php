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

/**
 * Announces the changes of standing that the dates make true (docs/design.md MEM-6, section 6.3): a
 * membership started, entered grace, lapsed, was paused or resumed. It decides nothing: each change is
 * the difference between the standing one day and the day before, as {@see MembershipFacts} derives
 * both, and the standing itself is never stored.
 *
 * Each change is announced once: the claim on a membership, a hook and a day is a row of the working
 * table `membership_announcements`, written in the transaction that announces it, so a second run, or an
 * operation that announced the change itself, finds the claim and announces nothing. A run looks back
 * over the last {@see LOOK_BACK_DAYS} days, so a missed run is made up for, and never before the day the
 * membership was made, so history brought in is never announced (MIG-23). A membership the import
 * source bills is left to that system, which is in charge of its standing (MIG-25). A suspension has
 * hooks of its own, from the people part, and is not read here.
 */
final readonly class MembershipAnnouncements
{
    /** How many days, today included, a run looks back over. */
    public const int LOOK_BACK_DAYS = 7;

    /** How many memberships a run reads at once. */
    private const int CHUNK = 200;

    /**
     * @param  ConnectionInterface  $database  The transaction of each announcement.
     * @param  WorkingStore  $store  Writes the claims.
     * @param  HookAnnouncer  $hooks  Announces.
     * @param  StandingService  $standings  The facts of each membership.
     * @param  MembershipDays  $days  Today, and the day a membership was made.
     */
    public function __construct(
        private ConnectionInterface $database,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private StandingService $standings,
        private MembershipDays $days,
    ) {}

    /**
     * Announce a change on a day unless it was announced already.
     *
     * @param  Membership  $membership  The membership.
     * @param  HookName  $hook  The change.
     * @param  string  $day  The day it came true, `Y-m-d`.
     * @param  string  $holderId  The holder's public id, which the hook names.
     * @return bool Whether it was announced now.
     */
    public function announceOnce(Membership $membership, HookName $hook, string $day, string $holderId): bool
    {
        return $this->database->transaction(function () use ($membership, $hook, $day, $holderId): bool {
            $claimed = $this->store->write(WorkingTable::MembershipAnnouncements, static fn (Builder $table): int => $table->insertOrIgnore([
                'membership_id' => $membership->id,
                'hook' => $hook->value,
                'on_day' => $day,
            ]));
            if ($claimed !== 1) {
                return false;
            }
            $this->hooks->announce($hook, ['membershipId' => $membership->public_id, 'personId' => $holderId, 'onDay' => $day]);

            return true;
        });
    }

    /**
     * Announce every change of the last days not announced yet.
     *
     * @return int How many were announced now.
     */
    public function announceChanges(): int
    {
        $today = $this->days->today();
        $from = MembershipFacts::addDays($today, 1 - self::LOOK_BACK_DAYS);
        $announced = 0;
        Membership::query()->where('billed_by', MembershipBiller::Here->value)->chunkById(self::CHUNK, function (Collection $chunk) use ($today, $from, &$announced): void {
            /** @var list<Membership> $memberships */
            $memberships = array_values($chunk->all());
            $facts = $this->standings->factsOf($memberships);
            $holders = Person::query()->whereIn('id', array_map(static fn (Membership $membership): int => $membership->person_id, $memberships))->pluck('public_id', 'id');
            foreach ($memberships as $membership) {
                $day = max($from, $this->days->dayOf($membership->created_at));
                while ($day <= $today) {
                    $hook = self::transition($facts[$membership->id]->standingOn(MembershipFacts::addDays($day, -1), false), $facts[$membership->id]->standingOn($day, false));
                    if ($hook !== null && $this->announceOnce($membership, $hook, $day, (string) $holders[$membership->person_id])) {
                        $announced++;
                    }
                    $day = MembershipFacts::addDays($day, 1);
                }
            }
        });

        return $announced;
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
            $before === Standing::Pending && $after->isMember() => HookName::MembershipStarted,
            $before === Standing::Good && $after === Standing::Grace => HookName::MembershipGraceStarted,
            $before->isMember() && $after === Standing::Lapsed => HookName::MembershipLapsed,
            default => null,
        };
    }
}
