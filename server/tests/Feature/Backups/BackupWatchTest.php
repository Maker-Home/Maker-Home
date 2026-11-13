<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupWatch;
use App\Support\Backups\BackupSettings;
use Illuminate\Support\Facades\DB;

/**
 * The watch on stale backups (docs/design.md OPS-36): a last good backup older than the setting allows
 * is reported once, at error, where the system faults queue reads it; a fresh one is not reported; and
 * a newer good backup that goes stale in its turn is a new report. The watch makes no backup itself.
 */
final class BackupWatchTest extends BackupsTestCase
{
    public function test_a_stale_backup_is_reported_once_and_a_fresh_one_not_at_all(): void
    {
        $this->settings->set(BackupSettings::STALE_AFTER_HOURS, 6);
        $this->travelPastEveryRun();
        $first = $this->app->make(BackupMaker::class)->run();
        $watch = $this->app->make(BackupWatch::class);
        $reports = fn (): array => array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));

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
        $this->assertSame('The last good backup is older than the setting allows', $reports()[0]['message']);
        $this->assertSame([$first->finishedAt->format('Y-m-d\TH:i:s\Z'), 6], [$reports()[0]['context']['lastGoodBackupAt'], $reports()[0]['context']['staleAfterHours']]);

        $this->app->make(BackupMaker::class)->run();
        $afterNewer = $watch->check();
        $this->travel(7)->hours();
        $newerStale = $watch->check();

        $this->assertSame([false, true], [$afterNewer, $newerStale]);
        $this->assertCount(2, $reports());
    }
}
