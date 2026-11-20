<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\Households;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\Standing;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\People\Household;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\Sequences;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Recovery\RecoverySettings;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The moments of a case of a failed payment, each announced once (docs/design.md PAY-22, PAY-23, PAY-26,
 * PAY-28, PAY-29, D63): the daily job asks, of every case not yet over, where it stands now, and announces
 * what has come. It decides nothing that is stored: each moment follows from where the case stands, and
 * is claimed in the working table of announcements so it is told once.
 *
 * A case over, recovered or ended, announces `recoveryCase.closed`; one ended because its membership
 * ended with something owed starts the come-back (PAY-29). An open case whose day for a personal contact
 * has come announces `recoveryCase.needsContact` (PAY-26). An open membership's case, held by no admin,
 * whose grace ends within the setting's days sends the final notice to every person on the plan, the
 * payer with the case's link (PAY-23, PAY-28). That notice is not a step of the case's sequence, since a
 * step is due a number of days after the sequence starts and grace ends on a day of its own, which an
 * admin may move: it is asked of the membership's standing each day. An open case whose hold has passed the
 * day the payer promised to pay by starts its sequence again, once (PAY-26).
 */
final readonly class RecoveryMoments
{
    /** How many cases are read at once. */
    private const int BATCH = 200;

    /**
     * @param  ConnectionResolverInterface  $connections  The transactions the hooks are announced in. Its default connection is asked at each call.
     * @param  RecoveryReader  $reader  Where each case stands.
     * @param  RecoveryAnnouncements  $announcements  The moments told already.
     * @param  RecoveryHolds  $holds  Starts a case's sequence again when its hold passes its day.
     * @param  HookAnnouncer  $hooks  Announces each moment.
     * @param  Sequences  $sequences  Starts the come-back.
     * @param  Notifier  $notifier  Sends the final notice.
     * @param  RecoveryTargets  $targets  Who it goes to.
     * @param  Memberships  $memberships  A case's membership.
     * @param  MembershipStandings  $standings  When its grace ends.
     * @param  Households  $households  Everyone on a family plan.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  The days before grace ends of the final notice.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RecoveryReader $reader,
        private RecoveryAnnouncements $announcements,
        private RecoveryHolds $holds,
        private HookAnnouncer $hooks,
        private Sequences $sequences,
        private Notifier $notifier,
        private RecoveryTargets $targets,
        private Memberships $memberships,
        private MembershipStandings $standings,
        private Households $households,
        private MembershipDays $days,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * A query of the public ids of the cases announced as over.
     */
    public function overCases(): Builder
    {
        return $this->announcements->casesAt(RecoveryAnnouncements::CLOSED);
    }

    /**
     * Announce, once, that a case is over, where it is, inside the caller's transaction: a retry that paid
     * it, an admin's closing, or the daily job.
     *
     * @param  RecoveryCase  $case  The case.
     * @return bool Whether it was announced now.
     */
    public function announceOver(RecoveryCase $case): bool
    {
        $standing = $this->reader->standing($case);
        if ($standing->isOpen() || ! $this->announcements->claim($case->public_id, RecoveryAnnouncements::CLOSED, $this->clock->now())) {
            return false;
        }
        $this->hooks->announce(HookName::RecoveryCaseClosed, ['recoveryCaseId' => $case->public_id, 'personId' => $this->reader->payerOf($case)->public_id, 'standing' => $standing->value]);
        $this->log->info('Recovery case over', ['recoveryCaseId' => $case->public_id, 'standing' => $standing->value]);

        return true;
    }

    /**
     * Announce every moment that has come, outside any transaction, as the daily job does.
     *
     * @return int How many moments were announced.
     *
     * @throws \LogicException When a transaction is open, which the notifier refuses.
     */
    public function announceDue(): int
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('The moments of cases are announced outside any transaction.');
        }
        $announced = 0;
        $after = 0;
        do {
            $batch = $this->reader->casesAfter($after, self::BATCH, $this->overCases());
            foreach ($batch as $case) {
                $after = $case->id;
                $announced += $this->announceFor($case);
            }
        } while (count($batch) === self::BATCH);

        return $announced;
    }

    /**
     * Announce what has come for one case.
     *
     * @param  RecoveryCase  $case  The case.
     * @return int How many moments were announced.
     */
    private function announceFor(RecoveryCase $case): int
    {
        $standing = $this->reader->standing($case);
        if (! $standing->isOpen()) {
            $over = $this->connections->connection()->transaction(fn (): bool => $this->announceOver($case));
            if ($standing === RecoveryCaseStanding::Ended && $this->reader->awaitsComeBack($case)) {
                $this->connections->connection()->transaction(fn (): bool => $this->sequences->start(RecoveryNotices::COME_BACK_SEQUENCE, $case->publicId()));
            }

            return $over ? 1 : 0;
        }
        $announced = 0;
        $hold = $this->reader->unreleasedHoldOf($case);
        if ($hold !== null && $this->reader->pastItsDay($hold) && $this->connections->connection()->transaction(fn (): bool => $this->holds->resumePastDay($case))) {
            $announced++;
        }
        if ($this->days->today() >= $this->reader->needsContactOn($case)) {
            $told = $this->connections->connection()->transaction(function () use ($case): bool {
                if (! $this->announcements->claim($case->public_id, RecoveryAnnouncements::NEEDS_CONTACT, $this->clock->now())) {
                    return false;
                }
                $this->hooks->announce(HookName::RecoveryCaseNeedsContact, ['recoveryCaseId' => $case->public_id, 'personId' => $this->reader->payerOf($case)->public_id]);

                return true;
            });
            $announced += $told ? 1 : 0;
        }
        if ($case->type === InvoiceLineType::MembershipTerm && $this->reader->liveHoldOf($case) === null && ! $this->announcements->was($case->public_id, RecoveryAnnouncements::FINAL_NOTICE)) {
            $announced += $this->finalNotice($case) ? 1 : 0;
        }

        return $announced;
    }

    /**
     * Send the final notice of a membership's case where its grace ends within the setting's days: to the
     * payer with the case's link, and to everyone else on the plan that day without it. The notifier sends
     * nothing twice for one cause, so a run that stopped before it claimed the moment tells nobody twice.
     *
     * @param  RecoveryCase  $case  The case.
     * @return bool Whether it was sent now.
     */
    private function finalNotice(RecoveryCase $case): bool
    {
        $membership = $this->memberships->find($case->for_record);
        if ($membership === null) {
            return false;
        }
        $now = $this->days->now();
        $before = $this->settings->integer(RecoverySettings::FINAL_NOTICE_DAYS_BEFORE);
        $endsOn = null;
        for ($ahead = 1; $ahead <= $before; $ahead++) {
            $standing = $this->standings->ownStandingsAt([$membership], $now->add(new \DateInterval('P'.$ahead.'D')))[$membership->id] ?? null;
            if ($standing === Standing::Lapsed || $standing === Standing::Ended) {
                $endsOn = $this->days->dayOf($now->add(new \DateInterval('P'.($ahead - 1).'D')));
                break;
            }
        }
        if ($endsOn === null || ($this->standings->ownStandingsAt([$membership], $now)[$membership->id] ?? null) !== Standing::Grace) {
            return false;
        }
        $payer = $this->targets->payerWithLink($case, ['endsOn' => $endsOn]);
        if ($payer === null) {
            return false;
        }
        $origin = RecoveryNotices::FINAL_NOTICE.'.'.$case->public_id;
        try {
            $this->notifier->send(RecoveryNotices::FINAL_NOTICE, $payer, $origin);
            $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
            $payerKey = $this->reader->payerOf($case)->id;
            foreach ($household === null ? [] : $this->households->peopleOn($household, $this->days->today()) as $person) {
                if ($person->id !== $payerKey) {
                    $this->notifier->send(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $this->targets->withoutLink($case, $person, ['endsOn' => $endsOn]), $origin);
                }
            }
        } catch (MessageNotYetSent) {
            $this->log->warning('A final notice waits for a transport that could not take it now', ['recoveryCaseId' => $case->public_id]);

            return false;
        }
        $this->connections->connection()->transaction(fn (): bool => $this->announcements->claim($case->public_id, RecoveryAnnouncements::FINAL_NOTICE, $this->clock->now()));
        $this->log->info('A final notice was sent before grace ends', ['recoveryCaseId' => $case->public_id, 'endsOn' => $endsOn]);

        return true;
    }
}
