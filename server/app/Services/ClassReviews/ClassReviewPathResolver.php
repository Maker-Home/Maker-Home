<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\PathRecordResolver;
use App\Models\ClassReviews\ClassReview;

/**
 * Resolves `classReviewId` in a path to its class review (docs/design.md SEC-10): one the caller may not
 * reach is then answered as one that names nothing.
 */
final readonly class ClassReviewPathResolver implements PathRecordResolver
{
    /**
     * The review an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ClassReview
    {
        return ClassReview::query()->where('public_id', $value)->first();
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
