<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\NoShows\RegistrationBlockState;
use App\Jobs\NoShows\SendRegistrationBlockNotice;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Services\People\StandingPeople;
use App\Support\Audit\RecordGone;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * An admin's decisions on a block from registering for missed classes (docs/design.md EVT-21): approving
 * it, declining it, and ending one that holds before it runs out. Each is one transaction: the person held
 * first, then the block's row for update, so two decisions of one block, or of one person's blocks, are
 * made one after the other and the second meets what the first wrote. Nothing here touches the
 * registrations the person holds.
 *
 * Approving settles the person's ladder first ({@see NoShowLadder::settle()}), so a block whose no-show was
 * excused or checked in since is withdrawn and not approved; it writes the days the ladder gives the
 * no-show's step now, starts now and ends at the start of the organization's day that many days after
 * today; the person is told and `registrationBlock.approved` announced; and the ladder is settled again, so
 * the next no-show that calls for a block may wait. Declining writes the reason, tells nobody and settles
 * again. Ending sets the end to now, with who and why, and marks the end as announced, as lifting a
 * suspension does; the person is told and `registrationBlock.ended` announced.
 */
final readonly class RegistrationBlockDecisions
{
    /**
     * @param  ConnectionInterface  $database  The transaction of each decision.
     * @param  StandingPeople  $people  Holds the person blocked.
     * @param  NoShowLadder  $ladder  Settles the person, and gives the step of the block's no-show.
     * @param  RegistrationBlockTerms  $terms  The days and the end an approval writes.
     * @param  HookAnnouncer  $hooks  Announces an approval and an end.
     * @param  Dispatcher  $jobs  Pushes each notice.
     */
    public function __construct(
        private ConnectionInterface $database,
        private StandingPeople $people,
        private NoShowLadder $ladder,
        private RegistrationBlockTerms $terms,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
    ) {}

    /**
     * Approve a block that waits.
     *
     * @param  RegistrationBlock  $block  The block.
     * @param  Person  $by  The admin who approves it.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one no longer waiting.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function approve(RegistrationBlock $block, Person $by): RegistrationBlock|Refusal
    {
        return $this->database->transaction(function () use ($block, $by): RegistrationBlock|Refusal {
            $person = $this->hold($block);
            $this->ladder->settle($person);
            $locked = $this->lock($block);
            if ($locked->state !== RegistrationBlockState::Pending) {
                return self::decided();
            }
            $found = array_values(array_filter($this->ladder->of([$person])[$person->id], static fn (NoShow $noShow): bool => $noShow->registration->id === $locked->event_registration_id));
            $days = $this->terms->daysOf(($found[0] ?? null)?->step)
                ?? throw new \LogicException('A block that still waits once its person is settled has a no-show that calls for one.');
            $now = CarbonImmutable::instance($this->terms->now());
            $locked->fill([
                'state' => RegistrationBlockState::Approved,
                'decided_by_person_id' => $by->id,
                'decided_at' => $now,
                'days' => $days,
                'starts_at' => $now,
                'ends_at' => CarbonImmutable::instance($this->terms->endAfter($days)),
            ]);
            $locked->save();
            $this->jobs->dispatch(new SendRegistrationBlockNotice(RegistrationBlockNotices::BLOCKED, $locked->public_id));
            $this->announce(HookName::RegistrationBlockApproved, $locked, $person);
            $this->ladder->settle($person);

            return $locked;
        });
    }

    /**
     * Decline a block that waits, with the admin's words. Nobody is told.
     *
     * @param  RegistrationBlock  $block  The block.
     * @param  Person  $by  The admin who declines it.
     * @param  string  $reason  Why.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one no longer waiting.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function decline(RegistrationBlock $block, Person $by, string $reason): RegistrationBlock|Refusal
    {
        return $this->database->transaction(function () use ($block, $by, $reason): RegistrationBlock|Refusal {
            $person = $this->hold($block);
            $locked = $this->lock($block);
            if ($locked->state !== RegistrationBlockState::Pending) {
                return self::decided();
            }
            $locked->fill([
                'state' => RegistrationBlockState::Declined,
                'decided_by_person_id' => $by->id,
                'decided_at' => CarbonImmutable::instance($this->terms->now()),
                'decline_reason' => $reason,
            ]);
            $locked->save();
            $this->ladder->settle($person);

            return $locked;
        });
    }

    /**
     * End a block that holds now, before it runs out.
     *
     * @param  RegistrationBlock  $block  The block.
     * @param  Person  $by  The admin who ends it.
     * @param  string  $reason  Why.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one that does not hold now.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function end(RegistrationBlock $block, Person $by, string $reason): RegistrationBlock|Refusal
    {
        return $this->database->transaction(function () use ($block, $by, $reason): RegistrationBlock|Refusal {
            $person = $this->hold($block);
            $locked = $this->lock($block);
            $now = CarbonImmutable::instance($this->terms->now());
            if ($locked->state !== RegistrationBlockState::Approved || $locked->starts_at === null || $locked->ends_at === null || $locked->starts_at > $now || $locked->ends_at <= $now) {
                return new Refusal(RefusalCode::RegistrationBlockDecided, 'You can\'t end this block, because it isn\'t active.', 'The block does not hold now.');
            }
            $locked->fill(['ends_at' => $now, 'ended_by_person_id' => $by->id, 'end_reason' => $reason, 'end_announced_at' => $now]);
            $locked->save();
            $this->jobs->dispatch(new SendRegistrationBlockNotice(RegistrationBlockNotices::ENDED, $locked->public_id));
            $this->announce(HookName::RegistrationBlockEnded, $locked, $person);

            return $locked;
        });
    }

    /**
     * Announce a hook of a block, with its id and its person's.
     *
     * @param  HookName  $hook  The hook.
     * @param  RegistrationBlock  $block  The block.
     * @param  Person  $person  Its person.
     */
    public function announce(HookName $hook, RegistrationBlock $block, Person $person): void
    {
        $this->hooks->announce($hook, ['registrationBlockId' => $block->public_id, 'personId' => $person->public_id]);
    }

    /**
     * Hold the block's person, inside the transaction.
     *
     * @param  RegistrationBlock  $block  The block.
     *
     * @throws RecordGone When the person was merged into another.
     */
    private function hold(RegistrationBlock $block): Person
    {
        $person = Person::query()->whereKey($block->person_id)->firstOrFail();
        $this->people->hold($person);

        return $person;
    }

    /**
     * The block's row, locked for the rest of the transaction.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    private function lock(RegistrationBlock $block): RegistrationBlock
    {
        return RegistrationBlock::query()->whereKey($block->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The refusal of deciding a block that no longer waits.
     */
    private static function decided(): Refusal
    {
        return new Refusal(RefusalCode::RegistrationBlockDecided, 'You can\'t decide this block, because it was already decided or withdrawn.', 'The block is not pending.');
    }
}
