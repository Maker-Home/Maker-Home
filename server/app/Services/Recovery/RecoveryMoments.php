<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Notifications\Channel;
use App\Enums\Recovery\RecoveryCaseStatus;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\Sequences;
use App\Services\Notifications\TextHours;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStepChannels;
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
 * admin may move: it is asked of the membership's standing each day. While the setting
 * {@see RecoverySettings::FINAL_NOTICE_BY_TEXT} is on, the payer's final notice also names the text channel,
 * so the one decider of channels sends it a text as it sends a step's: to a confirmed number the payer
 * consented to texts at, in the decent hours (MSG-9, NTF-7). A final notice sent outside those hours with
 * the setting on sends its text alone at the first run inside them while the setting is still on, the case
 * still open, held by no admin and its grace ends within the setting's days, once; one sent while the
 * setting was off is never texted later. The others on the plan are never sent a text. An open case whose
 * hold has passed the day the payer promised to pay by starts its sequence again, once (PAY-26).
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
     * @param  MembershipRepository  $memberships  A case's membership.
     * @param  MembershipStatuses  $statuses  When its grace ends.
     * @param  HouseholdRepository  $households  Everyone on a family plan.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  The days before grace ends of the final notice, and whether it also goes by text.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  SequenceStepChannels  $stepChannels  Names the final notice's channels, the text among them, for its send.
     * @param  TextHours  $textHours  Whether a text may be sent now.
     * @param  ChannelChoice  $choice  Whether the payer can be sent a text now, asked before a text alone is sent.
     * @param  NotificationCatalogue  $catalogue  The final notice as the catalogue holds it.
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
        private MembershipRepository $memberships,
        private MembershipStatuses $statuses,
        private HouseholdRepository $households,
        private MembershipDays $days,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private SequenceStepChannels $stepChannels,
        private TextHours $textHours,
        private ChannelChoice $choice,
        private NotificationCatalogue $catalogue,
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
        $this->hooks->announce(HookName::RecoveryCaseClosed, ['recoveryCaseId' => $case->public_id, 'personId' => $this->reader->payerOf($case)->public_id, 'status' => $standing->value]);
        $this->log->info('Recovery case over', ['recoveryCaseId' => $case->public_id, 'status' => $standing->value]);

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
            if ($standing === RecoveryCaseStatus::Ended && $this->reader->awaitsComeBack($case)) {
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
        if ($case->type === InvoiceLineType::MembershipTerm && $this->reader->liveHoldOf($case) === null) {
            if (! $this->announcements->was($case->public_id, RecoveryAnnouncements::FINAL_NOTICE)) {
                $announced += $this->finalNotice($case) ? 1 : 0;
            } elseif ($this->settings->boolean(RecoverySettings::FINAL_NOTICE_BY_TEXT) && ! $this->announcements->was($case->public_id, RecoveryAnnouncements::FINAL_NOTICE_TEXT)) {
                $announced += $this->finalNoticeByText($case) ? 1 : 0;
            }
        }

        return $announced;
    }

    /**
     * Send the final notice of a membership's case where its grace ends within the setting's days: to the
     * payer with the case's link, at each of their addresses (NTF-9), and to everyone else on the plan that day without it. While the setting
     * asks for it and the hours are decent, the payer's notice names the text channel too, so it goes by
     * text where the one decider allows. The others on the plan are sent theirs even where the payer's
     * waits for a transport, and the moment is then left unclaimed for the next run. The notifier sends
     * nothing twice for one cause, so a run that stopped before it claimed the moment tells nobody twice.
     *
     * @param  RecoveryCase  $case  The case.
     * @return bool Whether it was sent now.
     */
    private function finalNotice(RecoveryCase $case): bool
    {
        $membership = $this->memberships->find($case->for_record);
        $endsOn = $membership === null ? null : $this->graceEndsOn($membership);
        if ($membership === null || $endsOn === null) {
            return false;
        }
        $payer = $this->targets->payerEverywhereWithLink($case, ['endsOn' => $endsOn]);
        if ($payer === []) {
            return false;
        }
        $origin = $this->finalNoticeOrigin($case);
        $textOn = $this->settings->boolean(RecoverySettings::FINAL_NOTICE_BY_TEXT);
        $byText = $textOn && $this->textHours->decentNow();
        $waiting = false;
        foreach ($payer as $target) {
            try {
                $toPayer = fn (): null => $this->notifier->send(RecoveryNotices::FINAL_NOTICE, $target, $origin);
                if ($byText) {
                    $this->stepChannels->during($origin, [Channel::Email, Channel::ChatDirectMessage, Channel::Text], $toPayer);
                } else {
                    $toPayer();
                }
            } catch (MessageNotYetSent) {
                $waiting = true;
            }
        }
        // The others on the plan are told whatever waits for the payer (PAY-28); a run after this one sends
        // each of them nothing twice, the notifier holding to one message for one cause.
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payerKey = $this->reader->payerOf($case)->id;
        foreach ($household === null ? [] : $this->households->getPeopleOnDate($household, $this->days->today()) as $person) {
            if ($person->id === $payerKey) {
                continue;
            }
            try {
                $this->notifier->send(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $this->targets->withoutLink($case, $person, ['endsOn' => $endsOn]), $origin);
            } catch (MessageNotYetSent) {
                $waiting = true;
            }
        }
        if ($waiting) {
            $this->log->warning('A final notice waits for a transport that could not take it now', ['recoveryCaseId' => $case->public_id]);

            return false;
        }
        $this->connections->connection()->transaction(function () use ($case, $textOn, $byText): bool {
            $claimed = $this->announcements->claim($case->public_id, RecoveryAnnouncements::FINAL_NOTICE, $this->clock->now());
            // A notice sent while the setting is off is finished, and the setting switched on later texts
            // nobody about it; only one sent outside the decent hours with the setting on waits for its text.
            if (! $textOn || $byText) {
                $this->announcements->claim($case->public_id, RecoveryAnnouncements::FINAL_NOTICE_TEXT, $this->clock->now());
            }

            return $claimed;
        });
        $this->log->info('A final notice was sent before grace ends', ['recoveryCaseId' => $case->public_id, 'endsOn' => $endsOn]);

        return true;
    }

    /**
     * Send the payer's final notice by text alone, where it went outside the decent hours while the setting
     * asked for a text: only in the decent hours, while its grace still ends within the setting's
     * days, and only where the one decider allows a text to the payer now. It is sent for the notice's own
     * cause and starts on the text channel, so its email and its direct message are not sent again. The
     * moment is claimed once it is sent, or once the decider has said in the decent hours that it may not be.
     *
     * @param  RecoveryCase  $case  The case, open and held by no admin.
     * @return bool Whether it was sent now.
     */
    private function finalNoticeByText(RecoveryCase $case): bool
    {
        if (! $this->textHours->decentNow()) {
            return false;
        }
        $membership = $this->memberships->find($case->for_record);
        $endsOn = $membership === null ? null : $this->graceEndsOn($membership);
        $entry = $this->catalogue->find(RecoveryNotices::FINAL_NOTICE);
        $origin = $this->finalNoticeOrigin($case);
        if ($endsOn === null || $entry === null) {
            return false;
        }
        if (! $this->choice->works($entry, Channel::Text, Recipient::person($this->reader->payerOf($case)), $origin)) {
            // Tried in the decent hours, as the notice itself is when it goes in them: a payer who cannot be
            // sent a text now, for want of a confirmed number, consent or a transport, is not asked again,
            // though they consent the next day, as a notice that went in the hours is not texted later.
            $this->connections->connection()->transaction(fn (): bool => $this->announcements->claim($case->public_id, RecoveryAnnouncements::FINAL_NOTICE_TEXT, $this->clock->now()));

            return false;
        }
        $payer = $this->targets->payerWithLink($case, ['endsOn' => $endsOn]);
        if ($payer === null) {
            return false;
        }
        try {
            $this->stepChannels->during($origin, [Channel::Text], fn (): null => $this->notifier->send(RecoveryNotices::FINAL_NOTICE, $payer, $origin), Channel::Text);
        } catch (MessageNotYetSent) {
            $this->log->warning('A final notice by text waits for a transport that could not take it now', ['recoveryCaseId' => $case->public_id]);

            return false;
        }
        $this->connections->connection()->transaction(fn (): bool => $this->announcements->claim($case->public_id, RecoveryAnnouncements::FINAL_NOTICE_TEXT, $this->clock->now()));
        $this->log->info('A final notice was sent by text before grace ends', ['recoveryCaseId' => $case->public_id, 'endsOn' => $endsOn]);

        return true;
    }

    /**
     * The day a membership's grace ends, `Y-m-d`, where it is in grace now and its grace ends within the
     * setting's days; null otherwise.
     *
     * @param  Membership  $membership  The membership.
     */
    private function graceEndsOn(Membership $membership): ?string
    {
        $now = $this->days->now();
        $before = $this->settings->integer(RecoverySettings::FINAL_NOTICE_DAYS_BEFORE);
        $endsOn = null;
        for ($ahead = 1; $ahead <= $before; $ahead++) {
            $standing = $this->statuses->getOwnStatusesAt([$membership], $now->add(new \DateInterval('P'.$ahead.'D')))[$membership->id] ?? null;
            if ($standing === MembershipStatus::Lapsed || $standing === MembershipStatus::Ended) {
                $endsOn = $this->days->dayOf($now->add(new \DateInterval('P'.($ahead - 1).'D')));
                break;
            }
        }
        if ($endsOn === null || ($this->statuses->getOwnStatusesAt([$membership], $now)[$membership->id] ?? null) !== MembershipStatus::Grace) {
            return null;
        }

        return $endsOn;
    }

    /**
     * What a case's final notice is sent for, to the payer and the others on the plan alike.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function finalNoticeOrigin(RecoveryCase $case): string
    {
        return RecoveryNotices::FINAL_NOTICE.'.'.$case->public_id;
    }
}
