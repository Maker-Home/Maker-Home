<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupType;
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
     * A backup to read: the one named, or the newest good one of a type.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  ?string  $name  The one named, or null for the newest.
     * @param  ?BackupType  $type  What it must hold; for a name, anything when null.
     * @return array{0: StoredBackup, 1: ?BackupRunRecord} The backup, and its row when this server made it.
     *
     * @throws BackupFailure When there is none, it holds another type, or the destination cannot list.
     */
    public function find(ChosenDestination $destination, ?string $name, ?BackupType $type): array
    {
        $type ??= $name === null ? BackupType::Database : null;
        $record = $name === null ? $this->runs->lastGood($type ?? BackupType::Database, $destination->name) : $this->runs->backupNamed($name, $destination->name);
        if ($record !== null && $type !== null && $record->contents !== $type) {
            throw new BackupFailure(self::otherType($name ?? '', $record->contents, $type));
        }
        $stored = $record?->stored();
        if ($stored !== null) {
            return [$stored, $record];
        }
        foreach ($this->held($destination) as $one) {
            if ($name === null ? $one->type === $type : $one->name === $name) {
                if ($type !== null && $one->type !== $type) {
                    throw new BackupFailure(self::otherType($one->name, $one->type, $type));
                }

                return [$one, null];
            }
        }

        throw new BackupFailure($name === null ? 'There is no backup of the '.self::words($type ?? BackupType::Database).' to read.' : "There is no backup named {$name}.");
    }

    /**
     * The backup of another type made in the same run as a backup, found by the run's row or, where this
     * server has none, by the run's batch at the end of the names the destination lists.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  StoredBackup  $backup  The backup.
     * @param  ?BackupRunRecord  $record  Its row, when this server made it.
     * @param  BackupType  $type  What the other must hold.
     * @return ?array{0: StoredBackup, 1: ?BackupRunRecord} The other, and its row when this server made it;
     *                                                      null when the run made none.
     *
     * @throws BackupFailure When the destination lists and could not.
     */
    public function madeWith(ChosenDestination $destination, StoredBackup $backup, ?BackupRunRecord $record, BackupType $type): ?array
    {
        $batch = $record->batch ?? self::batchOf($backup->name);
        if ($batch === null) {
            return null;
        }
        $row = $this->runs->backupInBatch($batch, $type);
        $stored = $row?->stored();
        if ($stored !== null) {
            return [$stored, $row];
        }
        foreach ($this->held($destination) as $one) {
            if ($one->type === $type && self::batchOf($one->name) === $batch) {
                return [$one, null];
            }
        }

        return null;
    }

    /**
     * Every backup of a type the destination still holds, the newest first, each with its row when this
     * server made it. A destination that does not list gives the newest good one this server recorded.
     *
     * @param  ChosenDestination  $destination  The destination.
     * @param  BackupType  $type  What they hold.
     * @return list<array{0: StoredBackup, 1: ?BackupRunRecord}>
     *
     * @throws BackupFailure When the destination cannot list.
     */
    public function allOf(ChosenDestination $destination, BackupType $type): array
    {
        if (! $destination->lists) {
            $record = $this->runs->lastGood($type, $destination->name);
            $stored = $record?->stored();

            return $stored === null ? [] : [[$stored, $record]];
        }
        $all = [];
        foreach ($this->held($destination) as $one) {
            if ($one->type === $type) {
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
            throw new BackupFailure("The backup {$backup->name} as the destination gave it back does not match the digest recorded when it was created: it was changed or damaged.");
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
     * The run a backup's name says it was made in: the last part of `<type>-<time>-<batch>.mhbk`.
     *
     * @param  string  $name  The name.
     */
    public static function batchOf(string $name): ?string
    {
        return preg_match('/-([^-.]+)\.mhbk$/D', $name, $found) === 1 ? $found[1] : null;
    }

    /**
     * The failure of a backup that holds the other type.
     *
     * @param  string  $name  Its name.
     * @param  BackupType  $holds  What it holds.
     * @param  BackupType  $wanted  What it was to hold.
     */
    private static function otherType(string $name, BackupType $holds, BackupType $wanted): string
    {
        return "The backup {$name} holds the {$holds->words()}, not the {$wanted->words()}.";
    }

    /**
     * A type in words.
     *
     * @param  BackupType  $type  The type.
     */
    public static function words(BackupType $type): string
    {
        return $type->words();
    }
}
