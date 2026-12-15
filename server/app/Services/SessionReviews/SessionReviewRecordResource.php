<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\SessionReviews\ReadSessionReview;
use App\Http\Resources\SessionReviews\SessionReview as SessionReviewResource;
use App\Models\SessionReviews\SessionReview;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A session review as its read gives it to the caller, built again under the review's lock, for the check of
 * an answer's or a change's `If-Match` (docs/design.md API-26, EVT-47): the review's row is the one each write
 * of it locks, and the check takes it first. A caller without the read's permission drew no version, and is
 * asked no tag.
 */
final readonly class SessionReviewRecordResource implements PathRecordResource
{
    /** The path parameter that names a review. */
    public const string PARAMETER = 'sessionReviewId';

    /**
     * @param  SessionReviewResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private SessionReviewResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the review the path names and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the review among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?SessionReviewResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof SessionReview || ! $this->reads->isGrantedFor($caller, ReadSessionReview::class, $named)) {
            return null;
        }

        return $this->resources->of(SessionReview::query()->whereKey($named->id)->lockForUpdate()->firstOrFail());
    }
}
