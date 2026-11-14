<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Http\Requests\Access\CheckAccessRequest;
use App\Http\Resources\Access\AccessCheckAnswer;
use App\Services\Access\AccessCheck;
use App\Support\Api\Caller;

/**
 * Check a scanned credential, and record the check (docs/design.md ACC-8, ACC-13, API-11): one request
 * with one credential, answered with one flat answer whose `allowed` a door's or a machine's latch
 * follows.
 *
 * Every decision is answered 200, allowed or refused, so a caller branches on one field; any other status
 * means the caller itself has a problem, and is answered before anything is decided. A credential that
 * belongs to nobody, a code never made or one that no longer works, is answered exactly as any text that
 * is no code. Every check is recorded with who asked, the person if known, the answer and the reason, and
 * never with what was scanned. A second scan of one credential is answered as the first, and recorded
 * again. No session is opened yet: `sessionId` is empty and `seconds` is 0, and a caller holds its latch
 * for the time in its own settings. The credential is a secret, never logged, kept or repeated back.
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
     */
    public function __invoke(CheckAccessRequest $request): AccessCheckAnswer
    {
        return AccessCheckAnswer::of($this->check->start($request->credential(), Caller::of($request)->integrationKeyId));
    }
}
