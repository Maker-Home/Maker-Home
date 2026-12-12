<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\NoShows\ReadRegistrationBlock;
use App\Http\Resources\NoShows\RegistrationBlock as RegistrationBlockResource;
use App\Models\NoShows\RegistrationBlock;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;

/**
 * A block from registering as its read gives it to the caller, built again under the block's lock, for the check
 * of a decision's `If-Match` (docs/design.md API-26, API-28, EVT-21): the locks a decision takes, in its order, its
 * person held first, then the block's row ({@see RegistrationBlockDecisions::lock()}), so the check takes them in
 * the order an excuse of one of the person's no-shows takes them when it settles the person's blocks, and what
 * {@see ReadRegistrationBlock} answers. A caller without the read's permission drew no version, and is asked no tag.
 */
final readonly class RegistrationBlockRecordResource implements PathRecordResource
{
    /** The path parameter that names a block. */
    public const string PARAMETER = 'registrationBlockId';

    /**
     * @param  RegistrationBlockDecisions  $decisions  Takes the block's locks.
     * @param  RegistrationBlockResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the block the path names, after its person, and answer it as its read would; nothing where the read
     * would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the block among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When the block's person was merged into another.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RegistrationBlockResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof RegistrationBlock || ! $this->reads->isGrantedFor($caller, ReadRegistrationBlock::class, $named)) {
            return null;
        }

        return $this->resources->of([$this->decisions->lock($named)[1]])[0];
    }
}
