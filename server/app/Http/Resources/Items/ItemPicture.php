<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Items\ItemPicture as ItemPictureRecord;
use App\Support\PublicId;

/**
 * A picture of an item, as the API gives it (docs/design.md SVC-1, POR-20, SEC-17): its type, as its bytes
 * decided it, its size, and its width and height, as its header gave them. The picture itself is read by
 * its own operation, as a file, and its bytes never change under its id.
 */
final readonly class ItemPicture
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
     * @param  ItemPictureRecord  $picture  The picture, saved.
     * @param  StoredFile  $file  Its file.
     */
    public static function of(ItemPictureRecord $picture, StoredFile $file): self
    {
        return new self($picture->publicId(), $file->file_type, $file->size_bytes, $picture->width, $picture->height);
    }
}
