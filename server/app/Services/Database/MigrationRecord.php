<?php

declare(strict_types=1);

namespace App\Services\Database;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Psr\Clock\ClockInterface;

/**
 * Laravel's record of the migrations applied, which also keeps the moment each one applied, in UTC
 * (docs/design.md ADM-17, OPS-11). Every path that applies a migration goes through Laravel's migrator,
 * and the migrator records a migration through this, so the upgrade, an install and the tests' set-up all
 * write the moment in the statement that records the migration as applied. A migration run again is
 * recorded afresh, with the moment of that run.
 *
 * The column comes with a migration of its own (2026_11_19_499101). Until it has applied, a migration is
 * recorded as Laravel records it and no moment is read: whether the column is there is asked each time,
 * since a migration is recorded once and the record can be of a database made moments ago. That migration
 * is recorded after its own change, so it has a moment of its own.
 */
final class MigrationRecord extends DatabaseMigrationRepository
{
    /** The column that holds the moment. */
    private const string APPLIED_AT = 'applied_at';

    /**
     * @param  ConnectionResolverInterface  $resolver  The connections.
     * @param  string  $table  The record's table.
     * @param  ClockInterface  $clock  The moment a migration is recorded at.
     */
    public function __construct(ConnectionResolverInterface $resolver, string $table, private readonly ClockInterface $clock)
    {
        parent::__construct($resolver, $table);
    }

    /**
     * Record a migration as applied now.
     *
     * @param  string  $file  The migration's name.
     * @param  int  $batch  The number of the upgrade that applied it.
     */
    #[\Override]
    public function log(mixed $file, mixed $batch): void
    {
        $this->logAt((string) $file, (int) $batch, $this->clock->now());
    }

    /**
     * Record a migration as applied at a given moment, or at none.
     *
     * @param  string  $file  The migration's name.
     * @param  int  $batch  The number of the upgrade that applied it.
     * @param  ?\DateTimeInterface  $at  When it applied; null where that was never recorded.
     */
    public function logAt(string $file, int $batch, ?\DateTimeInterface $at): void
    {
        $record = ['migration' => $file, 'batch' => $batch];
        if ($this->keepsMoments()) {
            $record[self::APPLIED_AT] = $at === null ? null : \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        }
        $this->table()->insert($record);
    }

    /**
     * The moment each migration that has one applied, as the database wrote it, in UTC.
     *
     * @return array<string, string> By migration's name; empty on a database not yet installed or whose
     *                               record does not keep moments yet.
     */
    public function moments(): array
    {
        if (! $this->repositoryExists() || ! $this->keepsMoments()) {
            return [];
        }
        $moments = [];
        foreach ($this->table()->whereNotNull(self::APPLIED_AT)->pluck(self::APPLIED_AT, 'migration') as $name => $at) {
            $moments[(string) $name] = (string) $at;
        }

        return $moments;
    }

    /**
     * When one migration applied.
     *
     * @param  string  $file  The migration's name.
     * @return ?\DateTimeImmutable Null where it has not applied or no moment was recorded.
     */
    public function momentOf(string $file): ?\DateTimeImmutable
    {
        if (! $this->keepsMoments()) {
            return null;
        }
        $at = $this->table()->where('migration', $file)->value(self::APPLIED_AT);

        return is_string($at) ? new \DateTimeImmutable($at) : null;
    }

    /**
     * Whether the record has the column for the moment yet.
     */
    private function keepsMoments(): bool
    {
        return $this->getConnection()->getSchemaBuilder()->hasColumn($this->table, self::APPLIED_AT);
    }
}
