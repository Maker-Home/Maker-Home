<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Http\Requests\Access\EndToolSessionRequest;
use App\Models\Access\ToolSession;
use App\Services\Access\ToolSessions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * End a tool session (ACC-8, ACC-9, ACC-24): the reader that opened it says why it ended, Done, its timer,
 * the tool reported idle, or the reader switched the tool off itself, and when, where it could not send the
 * end at once. The first end heard stands: a repeat, or an end of a tool session ended already, changes
 * nothing and is answered the same, with no body. A tool session another key opened, and any caller that is
 * not the key that opened it, a person's token among them, are answered exactly as a tool session that does
 * not exist is answered that caller (SEC-10): `notFound` to a holder of the permission to end every tool
 * session, and to anyone else the refusal of the permission, which counts against the calling key's failure
 * limit as a guessed credential does.
 */
final readonly class EndToolSession
{
    /**
     * @param  ToolSessions  $sessions  The sessions.
     * @param  IntegrationKeyService  $keys  The key that calls, by its id.
     * @param  RecordPermissions  $records  Answers a session the caller did not open as one that does not exist.
     */
    public function __construct(private ToolSessions $sessions, private IntegrationKeyService $keys, private RecordPermissions $records) {}

    /**
     * @return ?Refusal Null for the empty answer, or, for a tool session the calling key did not open, the
     *                  refusal a tool session that does not exist is given that caller: `notFound` where it
     *                  holds the permission to end every tool session, `permissionMissing` where it does not.
     */
    public function __invoke(EndToolSessionRequest $request, ToolSession $toolSessionId): ?Refusal
    {
        $keyId = Caller::of($request)->integrationKeyId;
        $key = $keyId === null ? null : $this->keys->find($keyId->value);
        if ($key === null || $toolSessionId->integration_key_id !== $key->id) {
            return $this->records->asMissing($request, 'toolSessionId');
        }

        $this->sessions->end($toolSessionId, $key->id, $request->reason(), $request->endedAt());

        return null;
    }
}
