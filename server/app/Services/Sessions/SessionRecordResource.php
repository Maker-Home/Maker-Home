<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Calendar\ReadSession;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A session as its read gives it to the caller, built again under its row's lock, for the check of a
 * write's `If-Match` (docs/design.md API-26, API-25, ADM-1): what {@see ReadSession} answers that caller, the
 * facts that manage it to one who reads every session, and nothing to a caller the read would refuse
 * ({@see ReadPermission}, {@see SessionReadResources::readable()}), who so drew no version: a draft or a
 * private session to a caller who does not read every session.
 */
final readonly class SessionRecordResource implements PathRecordResource
{
    /** The path parameter that names a session. */
    public const string PARAMETER = 'sessionId';

    /**
     * @param  SessionReadResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller reaches the session by the permission the read declares.
     */
    public function __construct(
        private SessionReadResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the session the path names, after its run's first session where it is a later session of a run, and
     * answer it as its read would; nothing where the read would refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the session among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?SessionResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Session || ! $this->reads->isGrantedFor($caller, ReadSession::class, $named)) {
            return null;
        }
        // A session of a run locks its run's first session before itself, the order every write that takes two
        // sessions of one run takes them in (SessionRanges, SessionRepeats), so that none meets another reversed.
        if ($named->first_of_run_session_id !== null && $named->first_of_run_session_id !== $named->id) {
            Session::query()->whereKey($named->first_of_run_session_id)->lockForUpdate()->first();
        }
        $locked = Session::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->resources->readable($locked, $caller);
    }
}
