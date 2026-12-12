<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\ClassReviews\ReadClassReview;
use App\Http\Resources\ClassReviews\ClassReview as ClassReviewResource;
use App\Models\ClassReviews\ClassReview;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A class review as its read gives it to the caller, built again under the review's lock, for the check of
 * an answer's or a change's `If-Match` (docs/design.md API-26, EVT-47): the review's row is the one each write
 * of it locks, and the check takes it first. A caller without the read's permission drew no version, and is
 * asked no tag.
 */
final readonly class ClassReviewRecordResource implements PathRecordResource
{
    /** The path parameter that names a review. */
    public const string PARAMETER = 'classReviewId';

    /**
     * @param  ClassReviewResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private ClassReviewResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the review the path names and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the review among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?ClassReviewResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof ClassReview || ! $this->reads->isGrantedFor($caller, ReadClassReview::class, $named)) {
            return null;
        }

        return $this->resources->of(ClassReview::query()->whereKey($named->id)->lockForUpdate()->firstOrFail());
    }
}
