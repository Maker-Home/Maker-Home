<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Services\Permissions\RecordPermissions;
use Illuminate\Http\Request;

/**
 * That an operation's whole answer was not given to its caller (docs/design.md SEC-10, SEC-28): the
 * answer writer refused a record the caller may not be given, or an operation's own code refused its caller a
 * record ({@see RecordPermissions::notPermitted()}, {@see RecordPermissions::asMissing()}), or an operation that
 * decides by itself whom it gives, as the directory does, answered a person it does not give as not found. A
 * record the caller may not reach is counted as a refusal against the caller where the path is checked,
 * and so is an id that names nothing, so the writer or the operation marks the request and the
 * transaction step counts the refusal once the operation's transaction has ended, where a rollback cannot take it back. Without it a caller who reads
 * the security events could tell the two apart by their own count.
 *
 * An operation that takes a form request is handed a copy of the request, whose attributes are copied, not
 * shared. So one mark is put on the request before the copy is made, and cleared at the start of each try
 * ({@see self::begin()}): the copy holds the same mark, and a refusal marked on it is seen on the request the
 * transaction step counts.
 */
final class ResponseWithheld
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.answerWithheld';

    /** Whether the answer was withheld. */
    private bool $withheld = false;

    /**
     * Put a mark on a request, unmarked: before a form request is made from it, and again at the start of each
     * try of its operation, which clears the mark a try before left while the form request still holds it.
     *
     * @param  Request  $request  The request.
     */
    public static function begin(Request $request): void
    {
        $mark = $request->attributes->get(self::ATTRIBUTE);
        if ($mark instanceof self) {
            $mark->withheld = false;

            return;
        }
        $request->attributes->set(self::ATTRIBUTE, new self);
    }

    /**
     * Mark a request whose whole answer was not given.
     *
     * @param  Request  $request  The request, or a form request made from it.
     */
    public static function mark(Request $request): void
    {
        $mark = $request->attributes->get(self::ATTRIBUTE);
        if (! $mark instanceof self) {
            $mark = new self;
            $request->attributes->set(self::ATTRIBUTE, $mark);
        }
        $mark->withheld = true;
    }

    /**
     * Whether a request's whole answer was not given.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): bool
    {
        $mark = $request->attributes->get(self::ATTRIBUTE);

        return $mark instanceof self && $mark->withheld;
    }
}
