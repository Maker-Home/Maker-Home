<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportSchedules;
use Psr\Log\LoggerInterface;

/**
 * Sends the report schedules due today (docs/design.md REP-5), once a day: each for what its frequency
 * covers up to yesterday, to the holders of its role as they are now or to its shared place. Sending one
 * twice on a day makes no second run and tells nobody twice, so a run started again by hand is safe.
 */
final readonly class SendReportSchedules
{
    /**
     * Send them.
     *
     * @param  ReportSchedules  $schedules  The schedules.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ReportSchedules $schedules, MembershipDays $days, LoggerInterface $log): void
    {
        $day = $days->today();
        $sent = $schedules->sendDue($day);
        $log->info('Report schedules sent', ['day' => $day, 'sent' => $sent]);
    }
}
