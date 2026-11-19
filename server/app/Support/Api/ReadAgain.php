<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Request;

/**
 * The mark of a call that no person asked for, such as a page reading itself again (docs/design.md
 * SEC-21): `MH-Read-Again: 1`. Such a call is answered as any other, with the same permissions, the same
 * answer and the same audit of a sensitive read, and it does not stamp the sign-in session as used, so
 * neither the session's idle limit nor a role's powers are kept from running out by it.
 *
 * Any caller may send it, with any credential and with no permission: it can only bring the caller's own
 * session to its limits sooner, never keep one live or reach anything the caller could not reach without it.
 */
final class ReadAgain
{
    /** The header that marks the call. */
    public const string HEADER = 'MH-Read-Again';

    /** The one value that marks it. */
    private const string MARKED = '1';

    /**
     * Whether the request is marked as a call no person asked for: the header's value is exactly `1`.
     *
     * @param  Request  $request  The request.
     */
    public static function marks(Request $request): bool
    {
        return $request->headers->get(self::HEADER) === self::MARKED;
    }
}
