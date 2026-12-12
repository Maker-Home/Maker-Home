<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\RateLimit;
use App\Http\Middleware\SignInPages\LimitSignInPage;
use Illuminate\Http\Request;

/**
 * The mark that an ordinary answer is a failure (docs/design.md SEC-7): an answer that is not a refusal
 * and is still what a guesser gets, such as a form sent back with what was wrong. The code that answers
 * marks the request, and the limit's step counts the call as a failure of its class on the way out: on an
 * operation that declares it does ({@see RateLimit::countingMarkedResponses()}), and on a sign-in page
 * ({@see LimitSignInPage}). The mark is a yes and nothing more: it carries nothing of what was sent.
 *
 * The step puts the mark's holder on the request before the answer is made ({@see watch()}), and a form
 * request is a copy of the request that shares its holder, so a mark made on either is read on both.
 */
final class FailedResponse
{
    /** The request attribute the holder is kept under. */
    private const string ATTRIBUTE = 'mh.failedAnswer';

    /** Whether the answer is marked as a failure. */
    private bool $marked = false;

    /**
     * Made only by {@see watch()} and {@see mark()}.
     */
    private function __construct() {}

    /**
     * Put the holder on a request before its answer is made, so every copy of the request made after,
     * a form request among them, marks the same answer; a request that has one keeps it.
     *
     * @param  Request  $request  The call.
     */
    public static function watch(Request $request): void
    {
        self::holderOf($request);
    }

    /**
     * Mark a call's answer as a failure.
     *
     * @param  Request  $request  The call, or a form request made from it.
     */
    public static function mark(Request $request): void
    {
        self::holderOf($request)->marked = true;
    }

    /**
     * Clear a call's mark, keeping its holder: before a try of the call that is run again (API-28), whose answer
     * marks it afresh.
     *
     * @param  Request  $request  The call.
     */
    public static function clear(Request $request): void
    {
        $holder = $request->attributes->get(self::ATTRIBUTE);
        if ($holder instanceof self) {
            $holder->marked = false;
        }
    }

    /**
     * Whether a call's answer is marked as a failure.
     *
     * @param  Request  $request  The call.
     */
    public static function isMarked(Request $request): bool
    {
        $holder = $request->attributes->get(self::ATTRIBUTE);

        return $holder instanceof self && $holder->marked;
    }

    /**
     * The holder on a request, put there where there is none.
     *
     * @param  Request  $request  The call.
     */
    private static function holderOf(Request $request): self
    {
        $holder = $request->attributes->get(self::ATTRIBUTE);
        if (! $holder instanceof self) {
            $holder = new self;
            $request->attributes->set(self::ATTRIBUTE, $holder);
        }

        return $holder;
    }
}
