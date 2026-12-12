<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Contracts\PathRecordResolver;
use App\Models\Feedback\FeedbackReport;

/**
 * Resolves `feedbackReportId` in a path to its feedback report (docs/design.md SEC-10, ADM-19): one the
 * caller may not reach is then answered as one that names nothing.
 */
final readonly class FeedbackReportPathResolver implements PathRecordResolver
{
    /**
     * @param  FeedbackReportReader  $reader  The reports.
     */
    public function __construct(private FeedbackReportReader $reader) {}

    /**
     * The report an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?FeedbackReport
    {
        return $this->reader->find($value);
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
