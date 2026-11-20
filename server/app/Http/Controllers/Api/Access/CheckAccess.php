<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Enums\Access\AccessReason;
use App\Http\Requests\Access\CheckAccessRequest;
use App\Http\Resources\Access\AccessCheckAnswer;
use App\Services\Access\AccessCheck;
use App\Support\Api\Caller;
use App\Support\Api\FailedAnswer;
use App\Support\Refusal;

/**
 * Check a scanned credential, and record the check (docs/design.md ACC-8, ACC-13, API-11, SEC-7): one request
 * with one credential, answered with one flat answer whose `allowed` a door's or a machine's latch
 * follows.
 *
 * Every decision is answered 200, allowed or refused, so a caller branches on one field; any other status
 * means the caller itself has a problem, and is answered before anything is decided. A credential that
 * belongs to nobody, a code never made or one that no longer works, is answered exactly as any text that
 * is no code. Every check is recorded with who asked, the person if known, the answer and the reason, and
 * never with what was scanned. A second scan of one credential is answered as the first, and recorded
 * again. At a tool, an allowed check opens a session and answers its id and `seconds`, the tool's time,
 * and the holder's scan again at the same reader ends it or, on a tool that runs on only, extends it
 * (ACC-9). A scan that ends it is answered not allowed, `sessionEnded`, with the session's id, since only
 * the decider's yes switches a tool on: a reader that holds that session switches its tool off, and one
 * that does not hold it leaves its tool as it is. A tool with another open session is refused `inUse`. Elsewhere `sessionId` is empty and
 * `seconds` is 0, and a caller holds its latch for the time in its own settings. The credential is a
 * secret, never logged, kept or repeated back.
 *
 * A check whose credential belongs to nobody (`credentialUnknown`: no code, a code never made or no longer
 * working, a type the reader does not read) is what a guesser gets, so its answer is marked as a failure,
 * which the rate limit step counts against the calling key's failure limit: past it, every check from that
 * key is answered `overLimit` until the minute ends, and no other key is held. A refusal for a person's
 * standing, their pass or their phone, a place out of service, a tool in use, a scan off, and every check of a key in a
 * demonstration is a real answer to a real credential and is never marked. The mark changes nothing of
 * what the decider answers.
 */
final readonly class CheckAccess
{
    /**
     * @param  AccessCheck  $check  The check.
     */
    public function __construct(private AccessCheck $check) {}

    /**
     * Check it.
     *
     * @param  CheckAccessRequest  $request  The credential and the action.
     * @return AccessCheckAnswer|Refusal The answer, or a refusal with code `noCredential` for a key revoked
     *                                   while the check was deciding, as its next call is answered.
     */
    public function __invoke(CheckAccessRequest $request): AccessCheckAnswer|Refusal
    {
        $outcome = $this->check->start($request->credential(), Caller::of($request)->integrationKeyId);
        if ($outcome instanceof Refusal) {
            return $outcome;
        }
        if ($outcome->answer->reason() === AccessReason::CredentialUnknown) {
            FailedAnswer::mark($request);
        }

        return AccessCheckAnswer::of($outcome);
    }
}
