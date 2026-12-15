<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\PathRecordResolver;
use App\Models\SessionReviews\SessionReview;

/**
 * Resolves `sessionReviewId` in a path to its session review (docs/design.md SEC-10): one the caller may not
 * reach is then answered as one that names nothing.
 */
final readonly class SessionReviewPathResolver implements PathRecordResolver
{
    /**
     * The review an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SessionReview
    {
        return SessionReview::query()->where('public_id', $value)->first();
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
