<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Integrations\ImportType;
use Psr\Clock\ClockInterface;

/**
 * The time limit of one run while it reads (docs/design.md MIG-3, R86): the queue stops a run's worker
 * at the run's own limit, in the middle of whatever it is doing, and a run stopped so never records how
 * it ended. So before each page, and before each wait to ask again, the run checks that the page can
 * still end inside the limit, with the most one call to a plugin may take kept as the margin; where it
 * cannot, the run stops there ({@see RunOutOfTime}). It also counts the records read of each type, by
 * the source's id, for the sentence of a run that stopped.
 */
final class ImportTimeLimit
{
    /** @var array<string, array<string, true>> The source's ids of the records read, by type. */
    private array $read = [];

    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  \DateTimeImmutable  $began  When the run's worker began it.
     * @param  int  $limitSeconds  The run's time limit, in seconds.
     * @param  int  $marginSeconds  The most one call to a plugin may take, in seconds.
     */
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly \DateTimeImmutable $began,
        private readonly int $limitSeconds,
        private readonly int $marginSeconds,
    ) {}

    /**
     * Count records read.
     *
     * @param  ImportType  $type  Their type.
     * @param  list<string>  $externalIds  The source's ids of them.
     */
    public function counted(ImportType $type, array $externalIds): void
    {
        foreach ($externalIds as $id) {
            $this->read[$type->value][$id] = true;
        }
    }

    /**
     * Stop the run where a wait and one more call to its source might not end inside its time limit.
     *
     * @param  ImportType  $type  The type it is reading.
     * @param  int  $waitSeconds  How long it would wait before the call, in seconds.
     *
     * @throws RunOutOfTime When they might not.
     */
    public function stopIfNearlyUp(ImportType $type, int $waitSeconds = 0): void
    {
        $taken = (float) $this->clock->now()->format('U.u') - (float) $this->began->format('U.u');
        if ($taken + $waitSeconds + $this->marginSeconds < $this->limitSeconds) {
            return;
        }

        throw new RunOutOfTime(sprintf(
            'The run timed out while reading %s: it stopped before its time limit of %s, and nothing was changed. Read so far: %s. Increase the run time limit in the import settings, or retry when the source responds faster.',
            $type->value,
            self::duration($this->limitSeconds),
            $this->soFar(),
        ));
    }

    /**
     * How many records of each type it had read, in plain words.
     */
    private function soFar(): string
    {
        $parts = [];
        foreach ($this->read as $type => $ids) {
            $count = count($ids);
            $parts[] = number_format($count).' '.self::noun($type, $count);
        }
        if ($parts === []) {
            return 'none';
        }
        $last = array_pop($parts);

        return $parts === [] ? $last : implode(', ', $parts).' and '.$last;
    }

    /**
     * The word for some records of a type.
     *
     * @param  string  $type  The type's value.
     * @param  int  $count  How many.
     */
    private static function noun(string $type, int $count): string
    {
        if ($count !== 1) {
            return $type;
        }

        return match ($type) {
            ImportType::People->value => 'person',
            default => rtrim($type, 's'),
        };
    }

    /**
     * A time limit in plain words: in minutes where it is whole minutes, else in seconds.
     *
     * @param  int  $seconds  The limit, in seconds.
     */
    private static function duration(int $seconds): string
    {
        if ($seconds % 60 === 0) {
            $minutes = intdiv($seconds, 60);

            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }

        return "{$seconds} seconds";
    }
}
