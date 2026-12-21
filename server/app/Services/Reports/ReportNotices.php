<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;
use App\Support\Notifications\Wording;
use App\Support\Reports\KeptReportRun;
use App\Support\System\SystemSettings;

/**
 * The reports part's notices (docs/design.md REP-5, REP-8, SLK-8, SLK-10, MSG-2): a run is ready, to the
 * person it was run for, once a heavy one is done or a schedule ran it for them; a heavy run could not be
 * made, to its person, so nobody waits for one that never comes; and a schedule's post
 * to a destination. None carries a row: the person opens the run, which shows them only what they may
 * see. A post says the report's name and its day, and how many rows it found only for a report that
 * holds no personal data: a count of people of one type is told to everyone in the destination, so for a
 * report that holds personal data the post carries no count (SLK-9). A link goes only while a
 * first-party frontend is registered, and the words read whole without one. Each is sent outside any
 * transaction, once for one run or one schedule's day, the notifier sending nothing twice for one origin.
 */
final readonly class ReportNotices
{
    /** A run is ready, to its person. */
    public const string RUN_READY = 'report.ready';

    /** A heavy run could not be made, to its person. */
    public const string RUN_FAILED = 'report.failed';

    /** A schedule's post to a destination, of a report that holds no personal data. */
    public const string POSTED = 'report.posted';

    /** A schedule's post to a destination, of a report that holds personal data: with no count. */
    public const string POSTED_PERSONAL = 'report.postedPersonal';

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  SettingsReader  $settings  The organization's time zone.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  ReportDefinitions  $definitions  Whether a run's report shows the state as it stands when run.
     */
    public function __construct(
        private Notifier $notifier,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private ReportDefinitions $definitions,
    ) {}

    /**
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            new NotificationEntry(
                key: self::RUN_READY,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('{reportName} is ready', 'The report {reportName} for {day} is ready among your reports. {link}'), Wording::short('The report {reportName} for {day} is ready among your reports. {link}')],
                samples: ['reportName' => 'Sample report', 'day' => 'the day it is for', 'link' => 'the address of the run'],
            ),
            new NotificationEntry(
                key: self::RUN_FAILED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('{reportName} could not be generated', 'The report {reportName} for {day} could not be generated. Run it again, and tell an admin if it fails again. {link}'), Wording::short('The report {reportName} for {day} could not be generated. Run it again, and tell an admin if it fails again. {link}')],
                samples: ['reportName' => 'Sample report', 'day' => 'the day it is for', 'link' => 'the address of the reports'],
            ),
            new NotificationEntry(
                key: self::POSTED,
                hook: null,
                receivers: null,
                audience: Audience::Channel,
                channels: [Channel::ChatChannel],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::short('{reportName} for {day}: {rowCount} rows. {link}')],
                samples: ['reportName' => 'Sample report', 'day' => 'the day it is for', 'rowCount' => '12', 'link' => 'the address of the reports'],
            ),
            new NotificationEntry(
                key: self::POSTED_PERSONAL,
                hook: null,
                receivers: null,
                audience: Audience::Channel,
                channels: [Channel::ChatChannel],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::short('{reportName} for {day} is ready among the reports. {link}')],
                samples: ['reportName' => 'Sample report', 'day' => 'the day it is for', 'link' => 'the address of the reports'],
            ),
        ];
    }

    /**
     * Tell a person a run of theirs is ready.
     *
     * @param  Person  $person  Whom it was run for.
     * @param  string  $reportName  The report's name.
     * @param  KeptReportRun  $run  The run, done.
     *
     * @throws \LogicException Inside a transaction.
     */
    public function runReady(Person $person, string $reportName, KeptReportRun $run): void
    {
        $this->notifier->send(self::RUN_READY, new NotificationTarget(Recipient::person($person), [
            'reportName' => $reportName,
            'day' => $this->days($run),
            'link' => $this->link(FrontendPaths::with(FrontendPaths::ADMIN_REPORT_RUN_PAGE, ['reportKey' => $run->reportKey, 'reportRunId' => $run->publicId->value])),
        ]), self::RUN_READY.'.'.$run->publicId->value);
    }

    /**
     * Tell a person a heavy run of theirs could not be made.
     *
     * @param  Person  $person  Whom it was run for.
     * @param  string  $reportName  The report's name.
     * @param  KeptReportRun  $run  The run, failed.
     *
     * @throws \LogicException Inside a transaction.
     */
    public function runFailed(Person $person, string $reportName, KeptReportRun $run): void
    {
        $this->notifier->send(self::RUN_FAILED, new NotificationTarget(Recipient::person($person), [
            'reportName' => $reportName,
            'day' => $this->days($run),
            'link' => $this->link(FrontendPaths::ADMIN_REPORTS),
        ]), self::RUN_FAILED.'.'.$run->publicId->value);
    }

    /**
     * Post a schedule's report to its destination: with how many rows it found only where the report
     * holds no personal data.
     *
     * @param  TransportDestination  $destination  Where.
     * @param  string  $reportName  The report's name.
     * @param  KeptReportRun  $run  The run the schedule made, done.
     * @param  ?int  $rowCount  How many rows it found; null for a report that holds personal data.
     * @param  string  $origin  The schedule and its day, so a second send that day posts nothing.
     *
     * @throws \LogicException Inside a transaction.
     */
    public function posted(TransportDestination $destination, string $reportName, KeptReportRun $run, ?int $rowCount, string $origin): void
    {
        $values = ['reportName' => $reportName, 'day' => $this->days($run), 'link' => $this->link(FrontendPaths::ADMIN_REPORTS)];
        $key = $rowCount === null ? self::POSTED_PERSONAL : self::POSTED;
        if ($rowCount !== null) {
            $values = ['reportName' => $reportName, 'day' => $this->days($run), 'rowCount' => (string) $rowCount, 'link' => $values['link']];
        }
        $this->notifier->send($key, new NotificationTarget(Recipient::destination($destination), $values), $key.'.'.$origin);
    }

    /**
     * The day or the period a run is for, as words; for a report of the state now, the moment it was run,
     * in the organization's time zone.
     *
     * @param  KeptReportRun  $run  The run.
     */
    private function days(KeptReportRun $run): string
    {
        if ($this->definitions->find($run->reportKey)?->period() === ReportPeriodType::Now) {
            return $run->at->setTimezone(new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)))->format('Y-m-d H:i');
        }

        return $run->from === $run->to ? $run->from : $run->from.' to '.$run->to;
    }

    /**
     * The link to a page of the frontend; empty while no first-party frontend is registered, so a message
     * never carries a path alone (SLK-8).
     *
     * @param  string  $path  The page's path, from its first slash.
     */
    private function link(string $path): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return $frontend->isSet() ? $frontend->to($path) : '';
    }
}
