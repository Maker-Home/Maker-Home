<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PersonRecordAnswer;
use App\Contracts\ReachedPersonAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\KeepIdempotency;
use Illuminate\Http\Request;

/**
 * How many people an operation's answer held (docs/design.md REP-7, AUD-2, SEC-10): the distinct people
 * whose records ({@see PersonRecordAnswer}) the answer writer wrote, anywhere in the answer, a page's
 * items included. Only a record that is written counts: one left out, as a whole or of a list, is not
 * there to count. The writer keeps them on the request, each with the visibility classes of their fields
 * that left in it, and the transaction step reads them to record a key's export before the transaction
 * commits, and keeps them with a first answer to an idempotency key, so that a repeat is answered with
 * it only while the caller may still see as much of each ({@see KeepIdempotency}). So are the people it
 * named whom a rule of their part gave the caller ({@see ReachedPersonAnswer}), which a repeat asks of
 * that rule again.
 */
final readonly class PeopleAnswered
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.peopleAnswered';

    /** The request attribute the people named by a rule of their part are kept under. */
    private const string REACHED = 'mh.peopleReached';

    /**
     * Keep on a request the people its written answer held.
     *
     * @param  Request  $request  The request.
     * @param  array<string, list<VisibilityClass>>  $people  Each distinct person whose record was written, by
     *                                                        their public id, with the classes of their fields written.
     * @param  list<ReachedPerson>  $reached  Each person named whom a rule of their part gave the caller ({@see ReachedPersonAnswer}).
     */
    public static function keep(Request $request, array $people, array $reached = []): void
    {
        $request->attributes->set(self::ATTRIBUTE, $people);
        $request->attributes->set(self::REACHED, $reached);
    }

    /**
     * The people the answer to a request named whom a rule of their part gave the caller; none when no
     * answer was written with a body.
     *
     * @param  Request  $request  The request.
     * @return list<ReachedPerson>
     */
    public static function reachedOf(Request $request): array
    {
        $reached = $request->attributes->get(self::REACHED);

        return is_array($reached) ? array_values(array_filter($reached, static fn (mixed $person): bool => $person instanceof ReachedPerson)) : [];
    }

    /**
     * How many people the answer to a request held; none when no answer was written with a body.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): int
    {
        return count(self::classesOf($request));
    }

    /**
     * The people the answer to a request held, by their public id, each with the classes of their fields
     * written; none when no answer was written with a body.
     *
     * @param  Request  $request  The request.
     * @return array<string, list<VisibilityClass>>
     */
    public static function classesOf(Request $request): array
    {
        $people = $request->attributes->get(self::ATTRIBUTE);

        /** @var array<string, list<VisibilityClass>> */
        return is_array($people) ? $people : [];
    }
}
