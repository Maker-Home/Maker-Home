<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Registrations\ListSessionCheckIns;
use App\Http\Resources\Registrations\CheckIn as CheckInResource;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A check-in as the list of a session's check-ins gives it to the caller, its row there, built again under its
 * row's lock, for the check of a write's `If-Match` (docs/design.md API-26, EVT-9). A check-in has no read of
 * one. Its session is held, shared, and its registration's row and its own are locked, in the order the
 * changes of a check-in lock them. Nothing is answered to a caller the list would not give it: one without
 * the permission the list declares for the session, or one the roster does not give the person registered.
 */
final readonly class CheckInRecordResource implements PathRecordResource
{
    /** The path parameter that names a check-in. */
    public const string PARAMETER = 'checkInId';

    /**
     * @param  RegistrationResources  $resources  The list's row.
     * @param  RosterAuthorization  $authorization  Whether the roster gives the caller the person registered.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the session.
     */
    public function __construct(
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the check-in the path names, and answer it as the list would; nothing where the list would not
     * give it to the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the check-in among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?CheckInResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof CheckIn) {
            return null;
        }
        $session = CheckIns::lockedSession($named->instructedSessionKey());
        if (! $this->reads->isGrantedFor($caller, ListSessionCheckIns::class, $session)) {
            return null;
        }
        $registration = Registration::query()->whereKey($named->registration_id)->lockForUpdate()->first();
        $locked = CheckIn::query()->whereKey($named->id)->lockForUpdate()->first();
        if ($registration === null || $locked === null || $this->authorization->shown($caller, $session, [$registration]) === []) {
            return null;
        }

        return $this->resources->checkIns($session, [$locked])[0];
    }
}
