<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Support\Api\RefusalResponse;

/**
 * The limit on refused credentials (docs/design.md SEC-7, SEC-26, SEC-28): a credential that was sent and
 * is unknown, ended or run out, and a plugin's call that could not be proven, is counted against the
 * caller's address, so that guessing tokens or keys, or sending forged calls, is limited as a call with
 * no credential is.
 *
 * It is counted in one place and once: a count asked for inside a transaction is written when the
 * outermost transaction has ended, so it stands though the refused call rolls back, and is never written
 * twice, whatever store the counts are kept in. The answer is read from the counts as they stand when it
 * is asked. The step that identifies the caller asks it for each credential it refuses; the door of the
 * webhook queue proves each call first, stores a proven one whatever the count, and asks only for a call
 * it could not prove whether the address is past its number, answering such a call `overLimit` with no
 * row, and counting each it refuses below that number (R204); and the webhook queue's job asks it for a
 * call refused when its sender was asked back. A call to be asked back that carries no signature that
 * verified is counted as it is stored, before anything checks it, and the count is taken back once its
 * sender proves it (SEC-20's order): {@see countUnproven()} and {@see takeBack()}. The rate limits part binds it;
 * until that part is there, nothing is counted.
 */
interface RefusedCredentialLimit
{
    /**
     * Whether an address is past its number of refused credentials a minute, counting nothing.
     *
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, when it is past its number;
     *                          null when it is not.
     */
    public function overLimit(string $callerAddress): ?RefusalResponse;

    /**
     * Count one refused credential against an address.
     *
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, once the address is over its
     *                          limit; null when the credential's own refusal is the answer.
     */
    public function refusedCredential(string $callerAddress): ?RefusalResponse;

    /**
     * Count a call nobody has proven yet against an address, as a guess is counted before it is checked,
     * writing no security event: the call may yet be proven.
     *
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     */
    public function countUnproven(string $callerAddress): void;

    /**
     * Take back one count made by {@see countUnproven()}, once the call is proven; nothing when the count
     * has already ended with its minute.
     *
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     */
    public function takeBack(string $callerAddress): void;
}
