<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\NoShows\RegistrationBlockState;
use App\Jobs\NoShows\SendRegistrationBlockNotice;
use App\Jobs\NoShows\SettleNoShows;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Integrations\RollbackProofWrites;
use App\Services\People\UnmergedPeople;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An admin's decisions on a block from registering for missed classes (docs/design.md EVT-21): approving
 * it, declining it, and ending one that holds before it runs out. Each is one transaction: the person held
 * first, then the block's row for update, so two decisions of one block, or of one person's blocks, are
 * made one after the other and the second meets what the first wrote. Nothing here touches the
 * registrations the person holds.
 *
 * Approving settles the person's ladder first ({@see NoShowLadder::settle()}), so a block whose no-show was
 * excused or checked in since, or stopped counting when a setting or the session's seat limit changed, is
 * withdrawn and not approved. The approval is then refused, which rolls back the call and that withdrawal
 * with it, so the settling is pushed as a job that outlasts the rollback ({@see RollbackProofWrites}): the
 * withdrawal stands, the block leaves the list, and the refusal is told once and truthfully. It writes the days the ladder gives the
 * no-show's step now, starts now and ends at the start of the organization's day that many days after
 * today; the person is told and `registrationBlock.approved` announced; and the ladder is settled again, so
 * the next no-show that calls for a block may wait. Declining writes the reason, tells nobody and settles
 * again. Ending sets the end to now, with who and why, and marks the end as announced, as lifting a
 * suspension does; the person is told and `registrationBlock.ended` announced.
 *
 * The person held before the block's row is the order the settling of the person's ladder takes them in, so a
 * decision and an excuse of one of the person's no-shows, at once, are made one after the other. The check of a
 * decision's `If-Match` takes them through {@see lock()} ({@see RegistrationBlockRecordResource}).
 */
final readonly class RegistrationBlockDecisions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each decision. Its default connection is asked at each call.
     * @param  UnmergedPeople  $people  Holds the person blocked.
     * @param  NoShowLadder  $ladder  Settles the person, and gives the step of the block's no-show.
     * @param  RegistrationBlockTerms  $terms  The days and the end an approval writes.
     * @param  HookAnnouncer  $hooks  Announces an approval and an end.
     * @param  Dispatcher  $jobs  Pushes each notice, and the settling a refused approval leaves.
     * @param  RollbackProofWrites  $outlasting  Keeps that settling through the refused call's rollback.
     * @param  KeyColumns  $keyColumns  Writes who decided or ended it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private UnmergedPeople $people,
        private NoShowLadder $ladder,
        private RegistrationBlockTerms $terms,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private RollbackProofWrites $outlasting,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Approve a block that waits.
     *
     * @param  RegistrationBlock  $block  The block.
     * @param  ActedBy  $by  The admin who approves it, or the integration key.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one no longer waiting.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function approve(RegistrationBlock $block, ActedBy $by): RegistrationBlock|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($block, $by): RegistrationBlock|Refusal {
            [$person, $held] = $this->lock($block);
            $waited = $held->state === RegistrationBlockState::Pending;
            $this->ladder->settle($person);
            $locked = $this->row($block);
            if ($locked->state !== RegistrationBlockState::Pending) {
                if ($waited) {
                    $this->settleAfterwards($locked);
                }

                return self::decided();
            }
            $found = array_values(array_filter($this->ladder->getByPerson([$person])[$person->id], static fn (NoShow $noShow): bool => $noShow->registration->id === $locked->registration_id));
            $days = $this->terms->daysOf(($found[0] ?? null)?->step)
                ?? throw new \LogicException('A block that still waits once its person is settled has a no-show that calls for one.');
            $now = CarbonImmutable::instance($this->terms->now());
            $locked->fill([
                'state' => RegistrationBlockState::Approved,
                ...$this->keyColumns->columns($by, 'registration_blocks', 'decided'),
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
     * @param  ActedBy  $by  The admin who declines it, or the integration key.
     * @param  string  $reason  Why.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one no longer waiting.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function decline(RegistrationBlock $block, ActedBy $by, string $reason): RegistrationBlock|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($block, $by, $reason): RegistrationBlock|Refusal {
            [$person, $locked] = $this->lock($block);
            if ($locked->state !== RegistrationBlockState::Pending) {
                return self::decided();
            }
            $locked->fill([
                'state' => RegistrationBlockState::Declined,
                ...$this->keyColumns->columns($by, 'registration_blocks', 'decided'),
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
     * @param  ActedBy  $by  The admin who ends it, or the integration key.
     * @param  string  $reason  Why.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one that does not hold now.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function end(RegistrationBlock $block, ActedBy $by, string $reason): RegistrationBlock|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($block, $by, $reason): RegistrationBlock|Refusal {
            [$person, $locked] = $this->lock($block);
            $now = CarbonImmutable::instance($this->terms->now());
            if ($locked->state !== RegistrationBlockState::Approved || $locked->starts_at === null || $locked->ends_at === null || $locked->starts_at > $now || $locked->ends_at <= $now) {
                return new Refusal(RefusalCode::RegistrationBlockDecided, 'You can\'t end this block, because it isn\'t active.', 'The block does not hold now.');
            }
            $locked->fill(['ends_at' => $now, ...$this->keyColumns->columns($by, 'registration_blocks', 'ended'), 'end_reason' => $reason, 'end_announced_at' => $now]);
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
     * Push the settling of the block's person as a job that outlasts the rollback of a refused approval,
     * so the withdrawal its settling found is written where nothing undoes it.
     *
     * @param  RegistrationBlock  $block  The block the settling withdrew.
     */
    private function settleAfterwards(RegistrationBlock $block): void
    {
        $registration = Registration::query()->whereKey($block->registration_id)->firstOrFail();
        $sessionId = (string) Session::query()->whereKey($registration->session_id)->value('public_id');
        $registrationId = $registration->public_id;
        $this->outlasting->write(function () use ($sessionId, $registrationId): void {
            $this->jobs->dispatch(new SettleNoShows($sessionId, $registrationId));
        });
    }

    /**
     * Lock a block for a decision, inside the transaction: its person held first, then the block's row, the
     * order the settling of the person's ladder takes the same rows in. The check of a decision's `If-Match`
     * takes them through here ({@see RegistrationBlockRecordResource}).
     *
     * @param  RegistrationBlock  $block  The block.
     * @return array{0: Person, 1: RegistrationBlock} Its person, and the block as stored now.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function lock(RegistrationBlock $block): array
    {
        $person = Person::query()->whereKey($block->person_id)->firstOrFail();
        $this->people->hold($person);

        return [$person, $this->row($block)];
    }

    /**
     * The block's row, locked for the rest of the transaction.
     *
     * @param  RegistrationBlock  $block  The block.
     */
    private function row(RegistrationBlock $block): RegistrationBlock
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
