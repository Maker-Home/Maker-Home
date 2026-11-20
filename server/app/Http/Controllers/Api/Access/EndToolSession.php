<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Http\Requests\Access\EndToolSessionRequest;
use App\Models\Access\ToolSession;
use App\Services\Access\ToolSessions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * End a tool session (docs/design.md ACC-8, ACC-9, ACC-24): the reader that opened it says it ended, as
 * Done, its timer, the tool reported idle, or the reader switched the tool off itself, and when, where it
 * could not send the end at once. The first end heard stands: a repeat, or an end of a session ended
 * already, changes nothing and is answered the same, with no body. A session that does not exist, one
 * another key opened, and any caller that is not the key that opened it, a person's token among them,
 * which opens none, are answered alike as not found; that refusal is a failure, which the rate limit
 * step counts against the calling key's failure limit, so guessing ids counts as the check's guesses do.
 */
final readonly class EndToolSession
{
    /**
     * @param  ToolSessions  $sessions  The sessions.
     * @param  IntegrationKeyService  $keys  The key that calls, by its id.
     */
    public function __construct(private ToolSessions $sessions, private IntegrationKeyService $keys) {}

    /**
     * End it.
     *
     * @param  EndToolSessionRequest  $request  Why and when.
     * @param  ToolSession  $toolSessionId  The session the path named.
     * @return ?Refusal Null for the empty answer, or a refusal with code `notFound` for a session the
     *                  calling key did not open.
     */
    public function __invoke(EndToolSessionRequest $request, ToolSession $toolSessionId): ?Refusal
    {
        $keyId = Caller::of($request)->integrationKeyId;
        $key = $keyId === null ? null : $this->keys->find($keyId->value);
        if ($key === null) {
            return StandardRefusals::notFound();
        }

        $ended = $this->sessions->end($toolSessionId, $key->id, $request->reason(), $request->endedAt());

        return $ended instanceof Refusal ? $ended : null;
    }
}
