<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Files\FileRefusalReason;
use App\Enums\Files\StoredFileType;

/**
 * A picture's width and height, read from its own header and never by decoding it (docs/design.md
 * SEC-17): the one check of a picture sent, for a person's photo and an item's picture alike. A picture
 * whose header gives no width and height of a type taken (PNG, JPEG, WebP), or more than the largest
 * taken, is refused; the stored files then decide its type from its bytes and hold it to its size.
 */
final readonly class PictureMeasure
{
    /** The types of picture PHP reads a header of, by the stored type each is. */
    private const array HEADER_TYPES = [\IMAGETYPE_PNG => StoredFileType::Png, \IMAGETYPE_JPEG => StoredFileType::Jpeg, \IMAGETYPE_WEBP => StoredFileType::Webp];

    /**
     * @param  int  $maxBytes  The largest picture taken, in bytes.
     * @param  int  $maxWidth  The widest, in pixels.
     * @param  int  $maxHeight  The tallest, in pixels.
     */
    public function __construct(
        public int $maxBytes,
        public int $maxWidth,
        public int $maxHeight,
    ) {}

    /**
     * Measure a picture, read from its start and left at its start.
     *
     * @param  \SplFileObject  $picture  The picture.
     * @return array{0: int, 1: int}|FileRefused|null Its width and height; refused where its header gives
     *                                                none of a type taken, or more than the largest; null
     *                                                for one the stored files refuse anyway, empty or too
     *                                                large.
     */
    public function of(\SplFileObject $picture): array|FileRefused|null
    {
        $picture->rewind();
        $bytes = $picture->fread($this->maxBytes + 1);
        $picture->rewind();
        if ($bytes === false || $bytes === '' || strlen($bytes) > $this->maxBytes) {
            return null;
        }
        $size = getimagesizefromstring($bytes);
        if ($size === false || ! isset(self::HEADER_TYPES[$size[2]]) || $size[0] < 1 || $size[1] < 1) {
            return new FileRefused(FileRefusalReason::TypeNotTaken, 'That file is not a picture whose width and height can be read. Send a PNG, JPEG or WebP picture.');
        }
        if ($size[0] > $this->maxWidth || $size[1] > $this->maxHeight) {
            return new FileRefused(FileRefusalReason::TooLarge, 'That picture is larger than taken here: at most '.$this->maxWidth.' by '.$this->maxHeight.' pixels.');
        }

        return [$size[0], $size[1]];
    }
}
