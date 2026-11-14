<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PersonRecordAnswer;
use Illuminate\Http\Request;

/**
 * How many people an operation's answer held (docs/design.md REP-7, AUD-2, SEC-10): the distinct people
 * whose records ({@see PersonRecordAnswer}) the answer writer wrote, anywhere in the answer, a page's
 * items included. Only a record that is written counts: one left out, as a whole or of a list, is not
 * there to count. The writer keeps the count on the request, and the transaction step reads it to record
 * a key's export before the transaction commits.
 */
final readonly class PeopleAnswered
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.peopleAnswered';

    /**
     * Keep on a request how many people its written answer held.
     *
     * @param  Request  $request  The request.
     * @param  int  $count  How many distinct people's records were written.
     */
    public static function keep(Request $request, int $count): void
    {
        $request->attributes->set(self::ATTRIBUTE, $count);
    }

    /**
     * How many people the answer to a request held; none when no answer was written with a body.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): int
    {
        $count = $request->attributes->get(self::ATTRIBUTE);

        return is_int($count) ? $count : 0;
    }
}
