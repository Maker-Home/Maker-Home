<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\NoShows\ReadNoShowAppeal;
use App\Http\Resources\NoShows\NoShowAppeal as NoShowAppealResource;
use App\Models\NoShows\NoShowAppeal;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;

/**
 * An appeal of a no-show as its read gives it to the caller, built again under the appeal's lock, for the check
 * of a decline's `If-Match` (docs/design.md API-26, EVT-22): the locks a decline takes, in its order, its
 * registration's row first, then its person held, then the appeal's row ({@see NoShowAppeals::lock()}), so the
 * check takes them in the order an excuse of the same no-show takes them, and what {@see ReadNoShowAppeal}
 * answers. A caller without the read's permission drew no version, and is asked no tag.
 */
final readonly class NoShowAppealRecordResource implements PathRecordResource
{
    /** The path parameter that names an appeal. */
    public const string PARAMETER = 'noShowAppealId';

    /**
     * @param  NoShowAppeals  $appeals  Takes the appeal's locks.
     * @param  NoShowAppealResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private NoShowAppeals $appeals,
        private NoShowAppealResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the appeal the path names, after its registration and its person, and answer it as its read would;
     * nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the appeal among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When the appeal's person was merged into another.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?NoShowAppealResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof NoShowAppeal || ! $this->reads->isGrantedFor($caller, ReadNoShowAppeal::class, $named)) {
            return null;
        }

        return $this->resources->of($this->appeals->lock($named)[2]);
    }
}
