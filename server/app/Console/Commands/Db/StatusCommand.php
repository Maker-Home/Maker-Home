<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\SettingsReader;
use App\Enums\DeferredStepType;
use App\Services\Database\DiskGuard;
use App\Services\Database\MigrationCatalogue;
use App\Services\Database\MigrationStatus;
use App\Support\System\SystemSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh db status`: the migrations applied and pending, when each applied where that was recorded, every
 * deferred step and where it stands, and the database host's free disk.
 *
 * When a migration applied is shown in the organization's time zone, with its offset from UTC, and in
 * UTC where that zone cannot be read. A migration applied before the record kept the moment shows none.
 *
 * A step recorded as running whose migration's lock nobody holds was interrupted, and is shown so; the
 * next run of its migration starts it again.
 */
#[Signature('mh:db:status
    {--path=* : Another folder of migrations, as an absolute path}')]
#[Description('Show the migrations applied and pending, and the state of every deferred step')]
final class StatusCommand extends DatabaseCommand
{
    /**
     * Show the status.
     *
     * @param  MigrationCatalogue  $catalogue  Where the folders given are registered.
     * @param  MigrationStatus  $status  Where the migrations and their steps stand.
     * @param  DiskGuard  $guard  The free disk.
     * @param  SettingsReader  $settings  The organization's time zone.
     */
    public function handle(MigrationCatalogue $catalogue, MigrationStatus $status, DiskGuard $guard, SettingsReader $settings): int
    {
        if (! $this->registerFolders($catalogue, $this->option('path'))) {
            return self::FAILURE;
        }
        $applied = $status->applied();
        $pending = $status->waiting($applied);
        $files = $status->inCode();
        $this->line(count($applied).' migrations applied, '.count($pending).' pending.');
        $moments = $status->appliedAt();
        $zone = $moments === [] ? null : self::zone($settings);
        $rows = [];
        foreach (array_keys($applied) as $migration) {
            $at = $moments[$migration] ?? null;
            $rows[] = [
                $migration,
                array_key_exists($migration, $files) ? 'applied' : 'applied, no file here',
                $at === null || $zone === null ? '' : new \DateTimeImmutable($at)->setTimezone($zone)->format('Y-m-d H:i:sP'),
            ];
        }
        foreach ($pending as $migration) {
            $rows[] = [$migration, 'pending', ''];
        }
        if ($rows !== []) {
            $this->table(['Migration', 'State', 'Applied'], $rows);
        }

        $withSteps = $status->steps($status->withSteps(), true);
        $this->newLine();
        $this->line($withSteps === [] ? 'No migration has deferred steps.' : count($withSteps).' migrations have deferred steps.');
        foreach ($withSteps as $migration => $steps) {
            $stepRows = [];
            foreach ($steps->steps as $step) {
                $row = $step->row;
                $stepRows[] = [
                    $row->type === DeferredStepType::Cleanup ? 'cleanup' : (string) $row->position,
                    $row->description,
                    $step->state->value,
                    (string) $row->attempts,
                    $row->startedAt ?? '',
                    $row->endedAt ?? '',
                    $row->error ?? '',
                ];
            }
            $this->newLine();
            $this->line($migration.($steps->lockHeld ? ' (running now)' : ''));
            $this->table(['Step', 'What it does', 'State', 'Attempts', 'Started', 'Ended', 'Error'], $stepRows);
        }
        $this->newLine();
        $this->line($guard->describe());

        return self::SUCCESS;
    }

    /**
     * The organization's time zone, or UTC where it cannot be read.
     *
     * @param  SettingsReader  $settings  The system's settings.
     */
    private static function zone(SettingsReader $settings): \DateTimeZone
    {
        try {
            return new \DateTimeZone($settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
