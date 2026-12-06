<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Enums\Contract\StringFormat;
use App\Enums\Files\StoredFileType;
use App\Models\Courses\CoursePicture;
use App\Models\Events\EventPicture as EventPictureRecord;
use App\Models\Files\StoredFile;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * An event's picture, as the API gives it (docs/design.md EVT-1, EVT-38, SEC-17): the URL of its read, with
 * its id, and its width and height, as its header gave them. A general event's is its own, and a class's is
 * its course's, under the course picture's id at the class's own address. Its bytes never change under its
 * id, so a changed picture is a new URL.
 */
final readonly class EventPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readEventPicture` for it, which decides again who is given the bytes.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     * @param  StoredFileType  $fileType  Its type, decided from its bytes, which a listing's picture names and the answer does not.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public int $width,
        public int $height,
        private StoredFileType $fileType,
    ) {}

    /**
     * The answer for a picture.
     *
     * @param  EventPictureRecord|CoursePicture  $picture  The picture, saved: a general event's own, or a
     *                                                     class's course's.
     * @param  StoredFile  $file  Its file.
     * @param  string  $url  The URL of its read at the event's address.
     */
    public static function of(EventPictureRecord|CoursePicture $picture, StoredFile $file, string $url): self
    {
        return new self($picture->publicId(), $url, $picture->width, $picture->height, $file->file_type);
    }

    /**
     * Its media type, such as `image/png`, which a listing's picture carries (EVT-38).
     */
    public function mediaType(): string
    {
        return $this->fileType->mediaType();
    }
}
