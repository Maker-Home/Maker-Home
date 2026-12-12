<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Recovery\ReadRecoveryCase;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A payment problem as its read gives it to the caller, built again under the case's lock, for the check of a
 * hold's, a release's or a closing's `If-Match` (docs/design.md API-26, PAY-9): the lock each of those takes
 * first, and what {@see ReadRecoveryCase} answers without an include. A caller without the read's permission
 * drew no version, and is asked no tag.
 */
final readonly class RecoveryCaseRecordResource implements PathRecordResource
{
    /** The path parameter that names a case. */
    public const string PARAMETER = 'recoveryCaseId';

    /**
     * @param  RecoveryHolds  $holds  Takes the case's lock.
     * @param  RecoveryCaseResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private RecoveryHolds $holds,
        private RecoveryCaseResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the case the path names, and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the case among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RecoveryCaseDetail
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof RecoveryCase || ! $this->reads->isGrantedFor($caller, ReadRecoveryCase::class, $named)) {
            return null;
        }
        $this->holds->lock($named);

        return $this->resources->whole($named, $caller);
    }
}
