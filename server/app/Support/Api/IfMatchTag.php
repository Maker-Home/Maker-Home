<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\RequireIfMatch;
use Illuminate\Http\Request;

/**
 * What a write sent in `If-Match`, and the name of the record its tag is of (docs/design.md API-26),
 * kept on the request by {@see RequireIfMatch} for the check inside the write's transaction
 * ({@see IfMatchCheck}).
 */
final readonly class IfMatchTag
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.ifMatchTag';

    /**
     * @param  string  $of  The path parameter that names the record, or the record's registered type.
     * @param  ?string  $tag  The header's value as sent, trimmed; null where none was sent, and empty where it
     *                        was sent more than once. Whether it is one tag of the form {@see RecordTag::isTag()}
     *                        takes is asked by the check, and only of a caller who is given the record.
     */
    public function __construct(
        public string $of,
        public ?string $tag,
    ) {}

    /**
     * The tag kept on a request, if one is.
     *
     * @param  Request  $request  The request.
     */
    public static function on(Request $request): ?self
    {
        $tag = $request->attributes->get(self::ATTRIBUTE);

        return $tag instanceof self ? $tag : null;
    }

    /**
     * Keep this tag on a request.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }
}
