<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Contract\NoIfMatch;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\IfMatchTag;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether a write takes the version tag of the record it changes in `If-Match` (docs/design.md API-26, RFC
 * 9110 section 13.1.1): the one declaration of it, read by {@see OperationDeclarations}, written into the
 * contract, and held by the route walk, which fails a write that declares neither form.
 *
 * A write that changes, replaces, clears or removes a record or a part of one, or acts on the version a person
 * was shown, declares `RequireIfMatch::of('documentId')`, naming the path parameter whose record the tag is
 * of, or, for a record named by nothing of its own, the name its part registers for it
 * ({@see PathRecords::registerResource()}). The header as sent, or that none was, is kept on the request
 * ({@see IfMatchTag}), and the transaction's first act decides on it ({@see IfMatchCheck}). It is asked of a
 * caller who is given the record: a caller whom its read would give no answer drew no version, so nothing is
 * asked of them and a header they send is ignored. Which of the two a caller is, is known only once the record
 * is built for them under its lock, so the refusals of a header missing or of another form are given there.
 *
 * Any other write declares `RequireIfMatch::none(NoIfMatch::MakesRecord)`, with its reason. A header sent to
 * it is ignored, as HTTP's servers commonly do.
 *
 * The rule binds every caller alike, a person's browser, a personal token and an integration key: it is no
 * limit on a credential: who is asked is decided per caller by what their read would give them, the same for
 * every operation that declares it. The step stands in the fixed order right after
 * {@see RequireIdempotencyKey}; a repeat with a kept answer is answered with it before the check.
 */
final readonly class RequireIfMatch
{
    /** The header a write sends the record's tag in. */
    public const string HEADER = 'If-Match';

    /** The form that takes the tag. */
    public const string OF = 'of';

    /** The form that takes none, with its reason. */
    public const string NONE = 'none';

    /** Where the contract lists the shapes of a record given in several, any of whose tags the write takes. */
    public const string SHAPES = 'shapes';

    /**
     * The declaration of a write that takes the tag of the record one name stands for.
     *
     * @param  string  $name  The path parameter that names the record, or the record's registered type.
     */
    public static function of(string $name): string
    {
        return self::class.':'.self::OF.','.$name;
    }

    /**
     * The declaration of a write that takes no tag, with its reason.
     *
     * @param  NoIfMatch  $reason  Why it takes none.
     */
    public static function none(NoIfMatch $reason): string
    {
        return self::class.':'.self::NONE.','.$reason->value;
    }

    /**
     * Keep on the request what a write that takes the tag sent in `If-Match`, for the check inside its
     * transaction.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $form  {@see self::OF} or {@see self::NONE}.
     * @param  string  $value  The name the tag is of, or the reason none is taken.
     */
    public function handle(Request $request, Closure $next, string $form = '', string $value = ''): Response
    {
        if ($form === self::OF) {
            $sent = $request->headers->all(strtolower(self::HEADER));
            // Two headers are one value of another form, refused as one where the caller is asked.
            $tag = match (count($sent)) {
                0 => null,
                1 => is_string($sent[0]) ? trim($sent[0]) : '',
                default => '',
            };
            (new IfMatchTag($value, $tag))->keepOn($request);
        }

        return $next($request);
    }
}
