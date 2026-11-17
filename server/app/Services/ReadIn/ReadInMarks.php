<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Enums\ReadIn\ReadInType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * How far each read of a payment company's reports has come (docs/design.md SEC-45, D226): for a plugin
 * and a type of read, the moment up to which everything was read whole, so the next read goes on from
 * there. Working state, in `read_in_marks`, written through the working store. A mark only moves forward.
 */
final readonly class ReadInMarks
{
    /** The format a moment is written to the database in: microseconds and the offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $working  Writes the marks.
     * @param  ClockInterface  $clock  When a mark was moved.
     */
    public function __construct(
        private WorkingStore $working,
        private ClockInterface $clock,
    ) {}

    /**
     * The moment a plugin's read of a type is read whole up to; null where it was never read whole.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  ReadInType  $type  The type of read.
     */
    public function readUntil(int $pluginKey, ReadInType $type): ?\DateTimeImmutable
    {
        $value = $this->working->table(WorkingTable::ReadInMarks)->where('plugin_id', $pluginKey)->where('type', $type->value)->value('read_until');

        return is_string($value) ? CarbonImmutable::parse($value)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * Move a plugin's mark for a type of read forward to a moment, read whole up to it. A moment at or
     * before the mark leaves it where it is.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  ReadInType  $type  The type of read.
     * @param  \DateTimeImmutable  $until  The moment after the last one read whole.
     * @return bool Whether the mark moved.
     */
    public function moveTo(int $pluginKey, ReadInType $type, \DateTimeImmutable $until): bool
    {
        $utc = new \DateTimeZone('UTC');

        return $this->working->statement(
            WorkingTable::ReadInMarks,
            'INSERT INTO read_in_marks (plugin_id, type, read_until, updated_at) VALUES (?, ?, ?, ?)
                ON CONFLICT (plugin_id, type) DO UPDATE SET read_until = EXCLUDED.read_until, updated_at = EXCLUDED.updated_at
                WHERE read_in_marks.read_until < EXCLUDED.read_until',
            [$pluginKey, $type->value, $until->setTimezone($utc)->format(self::MOMENT_FORMAT), $this->clock->now()->setTimezone($utc)->format(self::MOMENT_FORMAT)],
        ) === 1;
    }
}
