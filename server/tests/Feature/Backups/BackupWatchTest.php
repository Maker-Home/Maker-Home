<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupWatch;
use App\Services\System\StoredLog;
use App\Services\Tasks\Details\SystemFaults;
use App\Support\Backups\BackupSettings;
use Illuminate\Support\Facades\DB;

/**
 * The watch on stale backups (docs/design.md OPS-36): a last good backup older than the setting allows
 * is reported once, at error, where the system faults task list reads it; a fresh one is not reported; a
 * newer good backup that goes stale in its turn is a new report; and a report the stored log no longer
 * holds is made again. The watch makes no backup itself.
 */
final class BackupWatchTest extends BackupsTestCase
{
    public function test_a_stale_backup_is_reported_once_and_a_fresh_one_not_at_all(): void
    {
        $this->settings->set(BackupSettings::STALE_AFTER_HOURS, 6);
        $this->travelPastEveryRun();
        $first = $this->app->make(BackupMaker::class)->run();
        $watch = $this->watch();
        $since = (int) DB::table('log_entries')->max('id');
        $reports = fn (): array => $this->reportsAfter($since);

        $fresh = $watch->check();
        $this->travel(5)->hours();
        $almost = $watch->check();
        $this->travel(2)->hours();
        $stale = $watch->check();
        $again = $watch->check();
        $runsBefore = DB::table('backup_runs')->count();
        $this->travel(1)->hours();
        $still = $watch->check();

        $this->assertSame([false, false, true, false, false], [$fresh, $almost, $stale, $again, $still]);
        $this->assertSame($runsBefore, DB::table('backup_runs')->count(), 'The watch makes no backup.');
        $this->assertCount(1, $reports());
        $this->assertSame('The last good backup is older than the setting allows', $reports()[0]->message);
        $context = (array) json_decode((string) $reports()[0]->context, true);
        $this->assertSame([$first->finishedAt->format('Y-m-d\TH:i:s\Z'), 6], [$context['lastGoodBackupAt'] ?? null, $context['staleAfterHours'] ?? null]);

        $this->app->make(BackupMaker::class)->run();
        $afterNewer = $watch->check();
        $this->travel(7)->hours();
        $newerStale = $watch->check();

        $this->assertSame([false, true], [$afterNewer, $newerStale]);
        $this->assertCount(2, $reports());
    }

    public function test_a_stale_backup_whose_report_was_purged_is_reported_again(): void
    {
        $this->settings->set(BackupSettings::STALE_AFTER_HOURS, 6);
        $this->travelPastEveryRun();
        $this->app->make(BackupMaker::class)->run();
        $watch = $this->watch();
        $since = (int) DB::table('log_entries')->max('id');
        $this->travel(7)->hours();
        $this->assertTrue($watch->check());

        $this->travel(2)->days();
        $this->app->make(StoredLog::class)->purge(1);
        $afterPurge = $watch->check();
        $again = $watch->check();

        $this->assertSame([true, false], [$afterPurge, $again], 'Reported again once its line is gone, and once only.');
        $this->assertCount(1, $this->reportsAfter($since), 'The new line is the one in the stored log.');
    }

    /**
     * The watch, writing its reports to the server's own log and so to the stored log, which it asks.
     */
    private function watch(): BackupWatch
    {
        return $this->app->make(BackupWatch::class, ['log' => $this->app->make('log')]);
    }

    /**
     * The stale backup's reports in the stored log, written after a line.
     *
     * @param  int  $since  The id of the last line before.
     * @return list<object{message: string, context: string}>
     */
    private function reportsAfter(int $since): array
    {
        /** @var list<object{message: string, context: string}> */
        return DB::table('log_entries')->where('id', '>', $since)->where('level', 'error')
            ->where('context', 'like', '%"'.SystemFaults::SHOWN_AS.'":"'.SystemFaults::SHOWN_AS_STALE_BACKUP.'"%')
            ->orderBy('id')->get(['message', 'context'])->all();
    }
}
