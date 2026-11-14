<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Support\PublicId;
use App\Support\Refusal;

/**
 * What a run found, as kept (docs/design.md REP-7, REP-9): every row its definition gave, up to the most
 * a run keeps, whether there were more, and the rows of the period before where they were asked for. It
 * is written to the run's row as JSON and read back the same way.
 */
final readonly class KeptReportResult
{
    /**
     * @param  list<ReportRowValues>  $rows  The rows, in order.
     * @param  bool  $truncated  Whether the definition found more than the run keeps.
     * @param  ?list<ReportRowValues>  $previous  The rows of the period before; null where not asked.
     */
    public function __construct(
        public array $rows,
        public bool $truncated,
        public ?array $previous = null,
    ) {}

    /**
     * The result as the JSON value its row keeps.
     *
     * @return array{rows: list<array{p: ?string, c: array<string, string|int|bool|null>}>, truncated: bool, previous: ?list<array{p: ?string, c: array<string, string|int|bool|null>}>}
     */
    public function toStored(): array
    {
        return [
            'rows' => self::rowsToStored($this->rows),
            'truncated' => $this->truncated,
            'previous' => $this->previous === null ? null : self::rowsToStored($this->previous),
        ];
    }

    /**
     * The result its row kept.
     *
     * @param  array<array-key, mixed>  $stored  The decoded JSON.
     *
     * @throws \UnexpectedValueException When it is not what {@see toStored()} writes.
     */
    public static function fromStored(array $stored): self
    {
        $rows = $stored['rows'] ?? null;
        $previous = $stored['previous'] ?? null;
        if (! is_array($rows) || ($previous !== null && ! is_array($previous))) {
            throw new \UnexpectedValueException('A kept report result holds no rows.');
        }

        return new self(self::rowsFromStored($rows), ($stored['truncated'] ?? false) === true, $previous === null ? null : self::rowsFromStored($previous));
    }

    /**
     * Rows as kept.
     *
     * @param  list<ReportRowValues>  $rows  The rows.
     * @return list<array{p: ?string, c: array<string, string|int|bool|null>}>
     */
    private static function rowsToStored(array $rows): array
    {
        return array_map(static fn (ReportRowValues $row): array => ['p' => $row->personId?->value, 'c' => $row->cells], $rows);
    }

    /**
     * Rows from what was kept.
     *
     * @param  array<array-key, mixed>  $stored  The kept rows.
     * @return list<ReportRowValues>
     *
     * @throws \UnexpectedValueException For a row that is not as kept.
     */
    private static function rowsFromStored(array $stored): array
    {
        $rows = [];
        foreach ($stored as $row) {
            if (! is_array($row) || ! is_array($row['c'] ?? null)) {
                throw new \UnexpectedValueException('A kept report row holds no cells.');
            }
            $person = $row['p'] ?? null;
            $cells = [];
            foreach ($row['c'] as $key => $value) {
                $cells[(string) $key] = is_string($value) || is_int($value) || is_bool($value) ? $value : null;
            }
            $personId = is_string($person) ? PublicId::fromText($person) : null;
            if ($personId instanceof Refusal) {
                throw new \UnexpectedValueException('A kept report row names a person by no id this system gives.');
            }
            $rows[] = new ReportRowValues($personId, $cells);
        }

        return $rows;
    }
}
