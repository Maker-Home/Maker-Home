<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportSchedules;
use App\Support\Audit\Actor;
use Psr\Log\LoggerInterface;

/**
 * Sends the report schedules for each day they were due and were not sent for (docs/design.md REP-5),
 * each to the holders of its role as they are now or to its shared place ({@see ReportSchedules}). The
 * reports part's service provider schedules it hourly, so a day the scheduler missed, or a send that
 * failed part way, is sent by a later run; a day is claimed before it is sent, so none is sent twice. It
 * is not a queued job: the scheduler runs it in the tick, with nobody acting, so it acts as the system,
 * with its key as the cause, and each send as the system at the request of the schedule's maker. A run
 * started while another is at work finds its lock and sends nothing.
 */
final readonly class SendReportSchedules
{
    /**
     * Send them.
     *
     * @param  ReportSchedules  $schedules  The schedules.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: the job acts as the system, with its key as the cause.
     */
    public function handle(ReportSchedules $schedules, MembershipDays $days, LoggerInterface $log, ActorContext $actors): void
    {
        $day = $days->today();
        $sent = $actors->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: ReportSchedules::CAUSE), static fn (): ?int => $schedules->sendDue($day));
        if ($sent === null) {
            $log->info('Report schedules were being sent by another run', ['day' => $day]);

            return;
        }
        $log->info('Report schedules sent', ['day' => $day, 'sent' => $sent]);
    }
}
