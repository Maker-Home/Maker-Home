<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Enums\Contract\StringFormat;
use App\Models\Courses\CoursePicture as CoursePictureRecord;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A course's picture, as the API gives it (docs/design.md EVT-1, EVT-38, SEC-17): the URL of its read, with
 * its id, and its width and height, as its header gave them. Every class of the course shows it as its own,
 * under the same id. Its bytes never change under its id, so a changed picture is a new URL.
 */
final readonly class CoursePicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readCoursePicture` for it, which decides again who is given the bytes.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public int $width,
        public int $height,
    ) {}

    /**
     * The answer for a picture.
     *
     * @param  CoursePictureRecord  $picture  The picture, saved.
     * @param  string  $url  The URL of its read.
     */
    public static function of(CoursePictureRecord $picture, string $url): self
    {
        return new self($picture->publicId(), $url, $picture->width, $picture->height);
    }
}
