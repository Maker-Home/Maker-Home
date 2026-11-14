<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Request;

/**
 * That an operation's whole answer was not given to its caller (docs/design.md SEC-10, SEC-28): the
 * answer writer answered a record the caller may not be given as not found, or an operation that decides
 * by itself whom it gives, as the directory does, answered a person it does not give as not found. A
 * record the caller may not reach is counted as a refusal against the caller where the path is checked,
 * and so is an id that names nothing, so the writer or the operation marks the request and the
 * transaction step counts the refusal once the operation's transaction has ended, where a rollback cannot take it back. Without it a caller who reads
 * the security events could tell the two apart by their own count.
 */
final readonly class AnswerWithheld
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.answerWithheld';

    /**
     * Mark a request whose whole answer was not given.
     *
     * @param  Request  $request  The request.
     */
    public static function mark(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    /**
     * Whether a request's whole answer was not given.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }
}
