<?php

declare(strict_types=1);

namespace App\Enums\Files;

use App\Support\Files\StoredFileDownload;

/**
 * The types of file the system keeps (docs/design.md SEC-17), each decided from the file's own bytes and
 * never from its name or from what the sender says it is. A binary type is known by the bytes it begins
 * with; a text type is a file whose every byte is UTF-8 text with no control character but tab, line
 * feed, form feed and carriage return, which only reading the whole file can show. No type here is one a
 * browser runs as a page or a script: no markup type and no drawing format that carries script. A text
 * type is kept whatever its text holds, markup and script among it, since text is text; it is only ever
 * served as its text type, plain or separated by commas, in a download a browser will not run: an
 * attachment, its type not to be guessed, under a policy that sandboxes it
 * ({@see StoredFileDownload}).
 */
enum StoredFileType: string
{
    /** A PNG picture. */
    case Png = 'png';

    /** A JPEG picture. */
    case Jpeg = 'jpeg';

    /** A GIF picture. */
    case Gif = 'gif';

    /** A WebP picture. */
    case Webp = 'webp';

    /** A PDF document. */
    case Pdf = 'pdf';

    /** Plain text in UTF-8. */
    case Text = 'text';

    /** Values separated by commas, as text in UTF-8. */
    case Csv = 'csv';

    /**
     * A program in the ELF format, as a piece of hardware runs it (docs/design.md HW-15). It is only ever
     * sent as bytes to be saved, never run by the server or a browser.
     */
    case Elf = 'elf';

    /** A WebM video, as a browser records a screen (docs/design.md ADM-19). */
    case Webm = 'webm';

    /** An MP4 video, as a browser records a screen (docs/design.md ADM-19). */
    case Mp4 = 'mp4';

    /** How many bytes from its start decide a binary type. */
    public const int HEAD_BYTES = 12;

    /**
     * The media type it is sent with.
     */
    public function mediaType(): string
    {
        return match ($this) {
            self::Png => 'image/png',
            self::Jpeg => 'image/jpeg',
            self::Gif => 'image/gif',
            self::Webp => 'image/webp',
            self::Pdf => 'application/pdf',
            self::Text => 'text/plain; charset=utf-8',
            self::Csv => 'text/csv; charset=utf-8',
            self::Elf => 'application/octet-stream',
            self::Webm => 'video/webm',
            self::Mp4 => 'video/mp4',
        };
    }

    /**
     * The extension a download's name is given.
     */
    public function extension(): string
    {
        return match ($this) {
            self::Jpeg => 'jpg',
            self::Text => 'txt',
            default => $this->value,
        };
    }

    /**
     * Whether it is a text type, decided by reading the whole file.
     */
    public function isText(): bool
    {
        return $this === self::Text || $this === self::Csv;
    }

    /**
     * Whether a file's first bytes are those of this binary type; a text type never matches here.
     *
     * @param  string  $head  The file's first {@see HEAD_BYTES} bytes, or all of it when shorter.
     */
    public function beginsLike(string $head): bool
    {
        return match ($this) {
            self::Png => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            self::Jpeg => str_starts_with($head, "\xFF\xD8\xFF"),
            self::Gif => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            self::Webp => strlen($head) >= 12 && str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            self::Pdf => str_starts_with($head, '%PDF-'),
            self::Elf => str_starts_with($head, "\x7FELF"),
            self::Webm => str_starts_with($head, "\x1A\x45\xDF\xA3"),
            self::Mp4 => strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp',
            self::Text, self::Csv => false,
        };
    }
}
