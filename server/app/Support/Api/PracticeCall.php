<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\RespondToPracticeSession;
use App\Support\Sessions\PracticeIds;
use Illuminate\Http\Request;

/**
 * The mark of a call on the practice session (docs/design.md EVT-48): an id of the practice session arrived in its
 * path, its input or its list's filter, and the caller is given the practice session. The steps that resolve ids
 * keep it on the request in place of the records, the step for a path that names no record passes it by, and
 * the step that answers the practice session answers it ({@see RespondToPracticeSession}): the
 * operation's own code never runs.
 */
final readonly class PracticeCall
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.practiceCall';

    /**
     * @param  ?string  $pathParameter  The first parameter of the path that holds a practice id; null where only the input or a filter does.
     * @param  ?string  $inputField  The full path of the first field of the input that holds one; null where none does.
     */
    public function __construct(
        public ?string $pathParameter,
        public ?string $inputField = null,
    ) {}

    /**
     * The mark a request carries; null for a call on no practice record.
     *
     * @param  Request  $request  The request.
     */
    public static function find(Request $request): ?self
    {
        $call = $request->attributes->get(self::ATTRIBUTE);

        return $call instanceof self ? $call : null;
    }

    /**
     * Keep the mark on a request, joined with one it carries already.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $kept = self::find($request);
        $request->attributes->set(self::ATTRIBUTE, $kept === null ? $this : new self($kept->pathParameter ?? $this->pathParameter, $kept->inputField ?? $this->inputField));
    }

    /**
     * Whether a value of a path, an input or a filter is an id of the practice session.
     *
     * @param  string|int|bool|object|array<mixed>|null  $value  The value: a string of a path or an input, or any other value of a query, which is none.
     */
    public static function names(mixed $value): bool
    {
        return is_string($value) && PracticeIds::is($value);
    }
}
