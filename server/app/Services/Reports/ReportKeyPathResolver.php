<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PathRecordResolver;
use App\Contracts\Reports\ReportDefinition;

/**
 * Resolves `reportKey` in a path (docs/design.md REP-4): a report of the catalogue, by its key. A key of
 * the wrong shape, or one the catalogue does not hold, is not found.
 */
final readonly class ReportKeyPathResolver implements PathRecordResolver
{
    /** What a key is: a lower-case letter, then letters and digits. */
    public const string KEY_PATTERN = '^[a-z][A-Za-z0-9]{0,39}$';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 40;

    /**
     * @param  ReportDefinitions  $definitions  The catalogue.
     */
    public function __construct(private ReportDefinitions $definitions) {}

    /**
     * The report a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ReportDefinition
    {
        return preg_match('/'.self::KEY_PATTERN.'/', $value) === 1 ? $this->definitions->find($value) : null;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
