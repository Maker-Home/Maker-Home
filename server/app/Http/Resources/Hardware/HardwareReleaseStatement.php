<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Contracts\TextResource;
use App\Support\HardwareReleases\ReleaseStatement;

/**
 * The signed statement of a release (docs/design.md HW-15), as the piece ordered to run it reads it: a few
 * lines of UTF-8 text, each ended by a line feed, that name the release, its version, the program's size and
 * SHA-256, the version it goes back from where it goes back, and last the server's Ed25519 signature over
 * every byte before it ({@see ReleaseStatement}). The piece checks it byte for byte against the public key
 * installed on it.
 */
final readonly class HardwareReleaseStatement implements TextResource
{
    /** The media type of the statement. */
    public const string MEDIA_TYPE = 'text/plain';

    /**
     * @param  string  $text  The whole statement, signed.
     */
    public function __construct(private string $text) {}

    /**
     * Plain text.
     */
    #[\Override]
    public static function mediaType(): string
    {
        return self::MEDIA_TYPE;
    }

    /**
     * The whole statement.
     */
    #[\Override]
    public function text(): string
    {
        return $this->text;
    }
}
