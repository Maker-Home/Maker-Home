<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * Loads the sample set of a development site, styled after the organization itself (docs/codingStandards.md,
 * Containers): the areas its sessions are held in, its programs and a calendar of events, its plans, its people with a year of money
 * behind them, the rest an admin keeps, and work left on every task list an admin opens, through the services as every fixture writes, as whoever the
 * caller sets as acting.
 *
 * The past is built by moving the clock. It is set back to where the walk begins, and each chapter makes
 * what it makes there, in a transaction of its own. Then the clock is walked forward a week at a step to the
 * real now, doing at each act's own moment what happened that week, each act in a transaction of its own.
 * Then, at the real now, each chapter makes what follows the clock: what a later load adds. The clock is
 * released whatever happens. A step that fails is undone and kept as its chapter's trouble, and the load
 * goes on with the steps after it, of that chapter and of the others. No transaction of the loader holds
 * the writes of two payers, so none takes the ledger's locks out of their one order: an act or a catching
 * up that writes for several payers runs outside any, each write in its own
 * ({@see SampleChapterOfManyPayers}), and keeps what it made before a failure.
 *
 * A load makes what is not there and changes nothing that is, so a second load on the same day adds
 * nothing. The size says how much: the whole set, or the small one the tests load.
 */
final readonly class SampleSetLoader
{
    /** @var list<SampleChapter> The chapters, in the order they are made. */
    private array $chapters;

    /**
     * @param  ConnectionInterface  $database  The transaction of each step.
     * @param  ClockInterface  $clock  The real now, as the load begins.
     * @param  SampleClock  $sampleClock  Moves the clock through the walk.
     * @param  OrganizationSamples  $organization  The organization's settings.
     * @param  AreaSamples  $areas  The areas sessions are held in, and the categories.
     * @param  ProgramSamples  $programs  The programs.
     * @param  SessionSamples  $sessions  The sessions.
     * @param  PlanSamples  $plans  The plans.
     * @param  PeopleSamples  $people  The people.
     * @param  MoneySamples  $money  The year of money.
     * @param  RestSamples  $rest  The rest.
     * @param  CardSamples  $cards  The paying members' saved cards.
     * @param  ToolSessionSamples  $toolSessions  The sessions at the sample tools over the past weeks.
     * @param  RegistrationSamples  $registrations  The registrations for sessions.
     * @param  InstructorSamples  $instructors  Who teaches some of the classes.
     * @param  AttendanceSamples  $attendance  The attendance taken at a past session.
     * @param  NoShowSamples  $noShows  The no-shows at past classes, with a warning and blocks that wait.
     * @param  TimeEntrySamples  $timeEntries  When the sample instructor started and stopped the timed session.
     * @param  PayArrangementSamples  $payArrangements  How each program pays its instructors.
     * @param  PersonEarningSamples  $personEarnings  One line of what the instructors earned, approved.
     * @param  PersonPaymentSamples  $personPayments  Two person payments, by check and by transfer.
     * @param  ReimbursementRequestSamples  $reimbursementRequests  Five reimbursement requests, on a class and from Billing, paid out and as credit.
     * @param  PayoutSamples  $payouts  The development payment plugin's payouts.
     * @param  SessionRequestSamples  $sessionRequests  The session requests and suggestions.
     * @param  TeachingOfferSamples  $teachingOffers  The offer to teach a program that needs a teacher.
     * @param  InstructorApplicationSamples  $instructorApplications  A program's active instructor, one not active, and an open instructor application.
     * @param  SessionChangeRequestSamples  $changeRequests  The request from an instructor to move a class.
     * @param  ShadowBillingSamples  $shadowBilling  The memberships the import source bills, and shadow billing beside them.
     * @param  RecoverySamples  $recovery  The cases of the members behind on their dues.
     * @param  CertificationSamples  $certifications  The certifications and who holds them.
     * @param  DoorSamples  $doors  The doors that take the access card, and the machine shop's certification.
     * @param  TaskSamples  $tasks  The tasks left on the task lists an admin opens.
     * @param  ReportedPaymentSamples  $reportedPayments  The disputes and the payment held, as the development payment plugin reports them.
     * @param  MailingListSamples  $mailingLists  The mailing lists and the broadcasts, every one a draft.
     * @param  AnnouncementSamples  $announcements  The announcements on the homes, none sent anywhere else.
     * @param  ReferralSamples  $referrals  The referral codes of three members, and referrals in each standing.
     * @param  ClosureSamples  $closures  The times the space is closed, after the last sample session.
     * @param  MemberRecordSamples  $memberRecords  A member's phones for the badge and ID checks, and an instructor's walk-in codes.
     * @param  SearchSamples  $search  The search engine of a development site, given its copy.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private SampleClock $sampleClock,
        OrganizationSamples $organization,
        AreaSamples $areas,
        ProgramSamples $programs,
        SessionSamples $sessions,
        PlanSamples $plans,
        PeopleSamples $people,
        MoneySamples $money,
        RestSamples $rest,
        CardSamples $cards,
        ToolSessionSamples $toolSessions,
        RegistrationSamples $registrations,
        InstructorSamples $instructors,
        AttendanceSamples $attendance,
        NoShowSamples $noShows,
        TimeEntrySamples $timeEntries,
        PayArrangementSamples $payArrangements,
        PersonEarningSamples $personEarnings,
        PersonPaymentSamples $personPayments,
        ReimbursementRequestSamples $reimbursementRequests,
        PayoutSamples $payouts,
        SessionRequestSamples $sessionRequests,
        TeachingOfferSamples $teachingOffers,
        InstructorApplicationSamples $instructorApplications,
        SessionChangeRequestSamples $changeRequests,
        ShadowBillingSamples $shadowBilling,
        RecoverySamples $recovery,
        CertificationSamples $certifications,
        DoorSamples $doors,
        TaskSamples $tasks,
        ReportedPaymentSamples $reportedPayments,
        MailingListSamples $mailingLists,
        AnnouncementSamples $announcements,
        ReferralSamples $referrals,
        ClosureSamples $closures,
        MemberRecordSamples $memberRecords,
        SearchSamples $search,
    ) {
        $this->chapters = [$organization, $areas, $programs, $sessions, $plans, $people, $money, $rest, $cards, $toolSessions, $registrations, $instructors, $payouts, $sessionRequests, $teachingOffers, $instructorApplications, $changeRequests, $shadowBilling, $recovery, $certifications, $doors, $payArrangements, $attendance, $noShows, $timeEntries, $personEarnings, $personPayments, $reimbursementRequests, $tasks, $reportedPayments, $mailingLists, $announcements, $referrals, $closures, $memberRecords, $search];
    }

    /**
     * Load the sample set.
     *
     * @param  SampleSize  $size  How much of it.
     * @return list<ChapterCount> What each chapter made and how long it took, in the chapters' order.
     */
    public function load(SampleSize $size): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $context = new SampleContext($size, $now, $now->modify('-'.($size->weeksWalked * 7).' days'));
        $made = [];
        $seconds = [];
        $troubles = [];
        foreach ($this->chapters as $chapter) {
            $made[$chapter->key()] = 0;
            $seconds[$chapter->key()] = 0.0;
            $troubles[$chapter->key()] = [];
        }
        /**
         * Make one step of a chapter, kept apart from the steps after it: a step that fails is undone and
         * why is kept as its chapter's trouble.
         *
         * @param  string  $key  The chapter, by its key.
         * @param  \Closure(): int  $work  The step, answering how many records it made.
         * @param  bool  $inTransaction  Whether it runs in a transaction of its own; a step outside any runs without one.
         */
        $step = function (string $key, \Closure $work, bool $inTransaction = true) use (&$made, &$seconds, &$troubles): void {
            $began = hrtime(true);
            try {
                $made[$key] += $inTransaction ? $this->database->transaction(static fn (): int => $work()) : $work();
            } catch (\LogicException|\RuntimeException $trouble) {
                $troubles[$key][] = $trouble->getMessage();
            }
            $seconds[$key] += (hrtime(true) - $began) / 1e9;
        };
        $manyPayers = [];
        foreach ($this->chapters as $chapter) {
            $manyPayers[$chapter->key()] = $chapter instanceof SampleChapterOfManyPayers;
        }
        try {
            $this->sampleClock->moveTo($context->walkStart);
            foreach ($this->chapters as $chapter) {
                $step($chapter->key(), static fn (): int => $chapter->start($context));
            }
            $actions = [];
            foreach ($this->chapters as $chapter) {
                array_push($actions, ...$chapter->actions($context));
            }
            // An act dated after the real now, such as one at an hour of today still to come, happens at the
            // real now, so that nothing a load writes is dated after the clock it was given and a second load
            // finds it counting already.
            $moments = array_map(static fn (SampleAction $action): \DateTimeImmutable => min($action->moment, $now), $actions);
            $order = array_keys($actions);
            usort($order, static fn (int $one, int $other): int => [$moments[$one], $one] <=> [$moments[$other], $other]);
            $weeks = [];
            foreach ($order as $index) {
                $week = intdiv(max(0, $moments[$index]->getTimestamp() - $context->walkStart->getTimestamp()), 7 * 86400);
                $weeks[$week][] = [$moments[$index], $actions[$index]];
            }
            ksort($weeks);
            foreach ($weeks as $week) {
                foreach ($week as [$moment, $action]) {
                    $this->sampleClock->atLeast($moment);
                    $step($action->chapter, $action->act, ! $manyPayers[$action->chapter]);
                }
            }
            $this->sampleClock->atLeast($now);
            foreach ($this->chapters as $chapter) {
                if ($chapter instanceof SampleChapterOutside) {
                    $step($chapter->key(), static fn (): int => $chapter->outside($context), false);
                }
            }
            foreach ($this->chapters as $chapter) {
                $step($chapter->key(), static fn (): int => $chapter->catchUp($context), ! $manyPayers[$chapter->key()]);
            }
        } finally {
            $this->sampleClock->release();
        }

        return array_map(static fn (SampleChapter $chapter): ChapterCount => new ChapterCount($chapter->key(), $chapter->words(), $made[$chapter->key()], $seconds[$chapter->key()], $troubles[$chapter->key()]), $this->chapters);
    }
}
