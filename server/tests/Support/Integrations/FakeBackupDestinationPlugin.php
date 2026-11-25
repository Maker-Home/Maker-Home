<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StoredBackup;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A working backup destination in memory (docs/design.md INT-5, OPS-34): it keeps each backup's bytes,
 * gives them back, lists them the newest first and removes them.
 */
final class FakeBackupDestinationPlugin implements BackupDestinationInterface, PluginFactReporter
{
    /** @var array<string, array{backup: StoredBackup, bytes: string}> What it holds, by name. */
    private array $held = [];

    /**
     * @param  ClockInterface  $clock  When a backup is stored.
     */
    public function __construct(private readonly ClockInterface $clock) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake destination is ready.');
    }

    /**
     * Keep a backup's bytes.
     *
     * @param  BackupObject  $backup  The backup.
     */
    #[\Override]
    public function store(BackupObject $backup): StoredBackup
    {
        $existing = $this->held[$backup->name] ?? null;
        if ($existing !== null && $existing['backup']->sha256 === $backup->sha256) {
            return $existing['backup'];
        }
        $bytes = (string) file_get_contents($backup->localPath);
        $stored = new StoredBackup($backup->name, $backup->type, strlen($bytes), hash('sha256', $bytes), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable(), 'memory:'.$backup->name);
        $this->held[$backup->name] = ['backup' => $stored, 'bytes' => $bytes];

        return $stored;
    }

    /**
     * Write a held backup's bytes to a file.
     *
     * @param  StoredBackup  $backup  The backup.
     * @param  string  $toPath  The file.
     */
    #[\Override]
    public function giveBack(StoredBackup $backup, string $toPath): true|Refusal
    {
        $held = $this->held[$backup->name] ?? null;
        if ($held === null) {
            return StandardRefusals::notFound();
        }
        file_put_contents($toPath, $held['bytes']);

        return true;
    }

    /**
     * The backups it holds, the newest first.
     *
     * @return list<StoredBackup>
     */
    #[\Override]
    public function stored(): array
    {
        $backups = array_map(static fn (array $held): StoredBackup => $held['backup'], array_values($this->held));
        usort($backups, static fn (StoredBackup $one, StoredBackup $other): int => $other->storedAt <=> $one->storedAt);

        return $backups;
    }

    /**
     * Remove a held backup.
     *
     * @param  StoredBackup  $backup  The backup.
     */
    #[\Override]
    public function remove(StoredBackup $backup): true|Refusal
    {
        if (! isset($this->held[$backup->name])) {
            return StandardRefusals::notFound();
        }
        unset($this->held[$backup->name]);

        return true;
    }

    /**
     * It says one line of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [new PluginFact('Type', 'A fake backup destination in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
