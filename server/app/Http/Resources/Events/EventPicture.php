<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Enums\Files\StoredFileType;
use App\Models\Events\EventPicture as EventPictureRecord;
use App\Models\Files\StoredFile;
use App\Support\PublicId;

/**
 * An event's picture, as the API gives it (docs/design.md EVT-38, SEC-17): its type, as its bytes decided
 * it, its size, and its width and height, as its header gave them. The picture itself is read by its own
 * operation, as a file, and its bytes never change under its id: a picture set in place of another has
 * another id.
 */
final readonly class EventPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     */
    public function __construct(
        public PublicId $id,
        public StoredFileType $type,
        public int $sizeBytes,
        public int $width,
        public int $height,
    ) {}

    /**
     * The answer for a picture.
     *
     * @param  EventPictureRecord  $picture  The picture, saved.
     * @param  StoredFile  $file  Its file.
     */
    public static function of(EventPictureRecord $picture, StoredFile $file): self
    {
        return new self($picture->publicId(), $file->file_type, $file->size_bytes, $picture->width, $picture->height);
    }
}
