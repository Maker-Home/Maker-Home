<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupKind;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\ChosenDestination;
use App\Support\Refusal;

/**
 * Finding a backup at the destination and taking it back (docs/design.md OPS-35, R84): what the restore
 * test, a restore into a named database and a decryption share.
 *
 * A backup is found by the row this server recorded when it was made, which carries its SHA-256, or,
 * when this server has no row of it, as the destination lists it. What it gives back must match the
 * SHA-256 the backup was made with.
 */
final readonly class BackupLibrary
{
    /**
     * @param  BackupRuns  $runs  The record of runs.
     */
    public function __construct(private BackupRuns $runs) {}

    /**
     * A backup to read: the one named, or the newest good one of a kind.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  ?string  $name  The one named, or null for the newest.
     * @param  ?BackupKind  $kind  What it must hold; for a name, anything when null.
     * @return array{0: StoredBackup, 1: ?BackupRunRecord} The backup, and its row when this server made it.
     *
     * @throws BackupFailure When there is none, it holds another kind, or the destination cannot list.
     */
    public function find(ChosenDestination $destination, ?string $name, ?BackupKind $kind): array
    {
        $kind ??= $name === null ? BackupKind::Database : null;
        $record = $name === null ? $this->runs->lastGood($kind ?? BackupKind::Database, $destination->name) : $this->runs->backupNamed($name, $destination->name);
        if ($record !== null && $kind !== null && $record->contents !== $kind) {
            throw new BackupFailure(self::otherKind($name ?? '', $record->contents, $kind));
        }
        $stored = $record?->stored();
        if ($stored !== null) {
            return [$stored, $record];
        }
        foreach ($this->held($destination) as $one) {
            if ($name === null ? $one->kind === $kind : $one->name === $name) {
                if ($kind !== null && $one->kind !== $kind) {
                    throw new BackupFailure(self::otherKind($one->name, $one->kind, $kind));
                }

                return [$one, null];
            }
        }

        throw new BackupFailure($name === null ? 'There is no backup of the '.self::words($kind ?? BackupKind::Database).' to read.' : "There is no backup named {$name}.");
    }

    /**
     * The backup of another kind made in the same run as a backup, found by the run's row or, where this
     * server has none, by the run's batch at the end of the names the destination lists.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  StoredBackup  $backup  The backup.
     * @param  ?BackupRunRecord  $record  Its row, when this server made it.
     * @param  BackupKind  $kind  What the other must hold.
     * @return ?array{0: StoredBackup, 1: ?BackupRunRecord} The other, and its row when this server made it;
     *                                                      null when the run made none.
     *
     * @throws BackupFailure When the destination lists and could not.
     */
    public function madeWith(ChosenDestination $destination, StoredBackup $backup, ?BackupRunRecord $record, BackupKind $kind): ?array
    {
        $batch = $record->batch ?? self::batchOf($backup->name);
        if ($batch === null) {
            return null;
        }
        $row = $this->runs->backupInBatch($batch, $kind);
        $stored = $row?->stored();
        if ($stored !== null) {
            return [$stored, $row];
        }
        foreach ($this->held($destination) as $one) {
            if ($one->kind === $kind && self::batchOf($one->name) === $batch) {
                return [$one, null];
            }
        }

        return null;
    }

    /**
     * Every backup of a kind the destination still holds, the newest first, each with its row when this
     * server made it. A destination that does not list gives the newest good one this server recorded.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupKind  $kind  What they hold.
     * @return list<array{0: StoredBackup, 1: ?BackupRunRecord}>
     *
     * @throws BackupFailure When the destination cannot list.
     */
    public function allOf(ChosenDestination $destination, BackupKind $kind): array
    {
        if (! $destination->lists) {
            $record = $this->runs->lastGood($kind, $destination->name);
            $stored = $record?->stored();

            return $stored === null ? [] : [[$stored, $record]];
        }
        $all = [];
        foreach ($this->held($destination) as $one) {
            if ($one->kind === $kind) {
                $all[] = [$one, $this->runs->backupNamed($one->name, $destination->name)];
            }
        }

        return $all;
    }

    /**
     * Take a backup back from the destination into a local file, and check it against the SHA-256 it
     * should have.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  StoredBackup  $backup  The backup.
     * @param  ?BackupRunRecord  $record  Its row, whose SHA-256 is the one it was made with; the one the
     *                                    destination lists when null.
     * @param  string  $file  The file to write, which the caller removes.
     *
     * @throws BackupFailure When the destination does not give backups back, does not give this one, or it
     *                       does not match.
     */
    public function takeBack(ChosenDestination $destination, StoredBackup $backup, ?BackupRunRecord $record, string $file): void
    {
        if (! $destination->givesBack) {
            throw new BackupFailure("The destination {$destination->name} does not give backups back, so none can be read from it.");
        }
        $given = $destination->destination->giveBack($backup, $file);
        if ($given instanceof Refusal) {
            throw new BackupFailure("The destination {$destination->name} did not give the backup {$backup->name} back: {$given->message}");
        }
        if (! is_file($file) || ! hash_equals($record->sha256 ?? $backup->sha256, (string) hash_file('sha256', $file))) {
            throw new BackupFailure("The backup {$backup->name} as the destination gave it back does not match the digest recorded when it was made: it was changed or damaged.");
        }
    }

    /**
     * What the destination holds.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @return list<StoredBackup> None when it does not list.
     *
     * @throws BackupFailure When it lists and could not.
     */
    private function held(ChosenDestination $destination): array
    {
        if (! $destination->lists) {
            return [];
        }
        $held = $destination->destination->stored();
        if ($held instanceof Refusal) {
            throw new BackupFailure("The destination {$destination->name} could not list its backups: {$held->message}");
        }

        return $held;
    }

    /**
     * The run a backup's name says it was made in: the last part of `<kind>-<time>-<batch>.mhbk`.
     *
     * @param  string  $name  The name.
     */
    private static function batchOf(string $name): ?string
    {
        return preg_match('/-([^-.]+)\.mhbk$/D', $name, $found) === 1 ? $found[1] : null;
    }

    /**
     * The failure of a backup that holds the other kind.
     *
     * @param  string  $name  Its name.
     * @param  BackupKind  $holds  What it holds.
     * @param  BackupKind  $wanted  What it was to hold.
     */
    private static function otherKind(string $name, BackupKind $holds, BackupKind $wanted): string
    {
        return "The backup {$name} holds the {$holds->words()}, not the {$wanted->words()}.";
    }

    /**
     * A kind in words.
     *
     * @param  BackupKind  $kind  The kind.
     */
    public static function words(BackupKind $kind): string
    {
        return $kind->words();
    }
}
