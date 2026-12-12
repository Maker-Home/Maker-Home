<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RefusalType;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\PendingFailure;
use Illuminate\Http\Request;

/**
 * The failure limit of every rate limit class (docs/design.md SEC-7, SEC-28, SEC-63): a call answered with
 * a refusal of a type that fails ({@see RefusalType::isFailure()}) is counted against its
 * source, by the source its class counts calls by and never by a target any caller can name, in each
 * minute of the clock, against a much lower number of its own, a setting. Past it, every call of that class from that source
 * is answered `overLimit` with the seconds to the minute's end, before anything it sent is looked at, so a
 * right guess and a wrong one are answered alike; the limit's own step asks it with the call's count. A
 * success does not clear the count, which ends with its minute, and a source that reaches the number again
 * is held one minute again, never longer.
 *
 * The rate limit step counts every call it lets through as a failure before the operation runs, so calls
 * sent side by side cannot pass the number, and settles it once the call is answered. So a source's calls
 * in flight at one instant count toward its failure number until each is answered, and a source with more
 * calls in flight than its number has the extra ones refused `overLimit` with `Retry-After`. The step that
 * identifies the caller counts each credential it refuses; an operation that refuses a secret or a code
 * sent in its body only records it ({@see recordRefusedCredential()}). Every count is written outside any transaction, so it stands though the call
 * rolls back. The rate limits part binds it; until that part is there, nothing is counted.
 *
 * The class whose failures its operation counts ({@see RateLimitClass::countsFailuresInItsOperation()}),
 * the webhook door's, is asked and counted by its call's address alone, the only source a call with no
 * proven caller has: the door proves a call first, stores a proven call whatever the count, and asks
 * only for a call it could not prove whether the address is past the number ({@see checkOverLimit()}),
 * answering such a call `overLimit` with no row; below it, it counts each call it refuses
 * ({@see countRefusedCredential()}), and each call to be asked back that carries no signature that verified
 * as it is stored, before anything checks it ({@see countUnproven()}), a count the webhook queue's job
 * takes back once the call's sender proves it ({@see decrementUnproven()}) (SEC-20, SEC-26, R204).
 */
interface FailureLimit
{
    /**
     * Count one failed call against its source in its class.
     *
     * @param  RateLimitClass  $class  The call's class.
     * @param  Request  $request  The call, whose caller and address the layer has read.
     */
    public function countFailure(RateLimitClass $class, Request $request): void;

    /**
     * Settle the failure the rate limit step counted for a call before it ran ({@see PendingFailure}): kept
     * for an answer that fails, taken back for any other answer and for a call that ended with none. The
     * security event of the failure that reached the number is written here, and a failure to write it
     * changes no answer.
     *
     * @param  PendingFailure  $pending  The failure counted for the call.
     * @param  bool  $failed  Whether the call's answer fails.
     */
    public function settleFailure(PendingFailure $pending, bool $failed): void;

    /**
     * Write a refused credential as a security event, and count it as a failure of the class against the
     * caller's address, the only source a call with no proven caller has.
     *
     * @param  RateLimitClass  $class  The class the route declares.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, when the address is past the
     *                          class's failure number, nothing counted; null once the failure is counted,
     *                          when the credential's own refusal is the answer.
     */
    public function countRefusedCredential(RateLimitClass $class, string $callerAddress): ?RefusalResponse;

    /**
     * Write a secret or a code that an operation refused as a `badCredential` security event against the
     * caller's address, counting nothing: the operation's refusal is a failure of its class, which the
     * rate limit step counts, so the guess is counted once. The event records, and limits nothing.
     *
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     */
    public function recordRefusedCredential(string $callerAddress): void;

    /**
     * Whether an address is past the class's failure number in the minute now is in, counting nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, the seconds to the minute's
     *                          end, when it is past the number; null when it is not.
     */
    public function checkOverLimit(RateLimitClass $class, string $callerAddress): ?RefusalResponse;

    /**
     * Count one failure of the class against an address for a call nobody has proven yet, as a guess is
     * counted before it is checked, writing no security event: the call may yet be proven.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     */
    public function countUnproven(RateLimitClass $class, string $callerAddress): void;

    /**
     * Take back one failure counted by {@see countUnproven()} in the minute now is in, once the call is
     * proven, never below nothing. A count made in an earlier minute has ended with it, and its caller
     * takes nothing back for it, since taking one off the minute now would take another call's.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     */
    public function decrementUnproven(RateLimitClass $class, string $callerAddress): void;
}
