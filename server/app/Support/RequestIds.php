<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The shape of a request id (docs/design.md LOG-2): letters and digits, from the length of the server's own
 * ids, which {@see PublicIdGenerator} draws, to 64, so a frontend's own longer id is taken and the ids of
 * requests on file keep their shape. A request id names no record, so it is never checked as a public id.
 */
final readonly class RequestIds
{
    /** The shape, anchored at both ends. */
    public const string PATTERN = '/\A[A-Za-z0-9]{'.PublicId::LENGTH.',64}\z/';

    /**
     * Whether a text has the shape of a request id.
     */
    public static function isWellFormed(string $text): bool
    {
        return preg_match(self::PATTERN, $text) === 1;
    }
}
