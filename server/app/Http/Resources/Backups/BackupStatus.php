<?php

declare(strict_types=1);

namespace App\Http\Resources\Backups;

use App\Support\Backups\BackupState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * The state of the backups, as the API gives it (OPS-36): the last good backup, the last
 * backup of the stored files that holds every file whole, the last tested restore, and whether the backup
 * is stale.
 */
#[Example(['stale' => false])]
final readonly class BackupStatus
{
    /**
     * @param  ?LastGoodBackup  $lastGoodBackup  The newest backup of the database that succeeded; null when there is none. Derived.
     * @param  ?LastRestoreTest  $lastRestoreTest  The newest restore test, however it ended; null when there has been none. Derived.
     * @param  bool  $stale  Whether there is no good backup, or the last one is older than the setting allows. Derived.
     * @param  ?LastGoodBackup  $lastWholeStoredFiles  The newest backup of the stored files that holds every file its
     *                                                 database recorded whole; null when there is none. It can be
     *                                                 older than the last good backup, whose files were not all read. Derived.
     */
    public function __construct(
        #[Derived] public ?LastGoodBackup $lastGoodBackup,
        #[Derived] public ?LastRestoreTest $lastRestoreTest,
        #[Derived] public bool $stale,
        #[Derived] public ?LastGoodBackup $lastWholeStoredFiles,
    ) {}

    /**
     * The answer for a state.
     *
     * @param  BackupState  $state  The state now.
     *
     * @throws \LogicException When a good backup's row has no size or location, which only a broken row can be.
     */
    public static function of(BackupState $state): self
    {
        $good = $state->lastGoodBackup;
        $test = $state->lastRestoreTest;

        return new self(
            $good === null ? null : LastGoodBackup::of($good),
            $test === null ? null : new LastRestoreTest($test->finishedAt, $test->outcome),
            $state->stale,
            $state->lastWholeStoredFiles === null ? null : LastGoodBackup::of($state->lastWholeStoredFiles),
        );
    }
}
