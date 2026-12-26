<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Enums\Contract\StringFormat;
use App\Models\Programs\ProgramPicture as ProgramPictureRecord;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A program's picture, as the API gives it (EVT-1, EVT-38, SEC-17): the URL of its read, with
 * its id, and its width and height, as its header gave them. Every session of the program shows it as its own,
 * under the same id. Its bytes never change under its id, so a changed picture is a new URL.
 */
#[Example(['id' => 'Bs5kD8tL', 'url' => 'https://server.example.org/api/v1/programs/Bs5kD8tL/pictures/Hn6bT2sW', 'width' => 1200, 'height' => 800])]
final readonly class ProgramPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readProgramPicture` for it, which decides again who is given the bytes.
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
     * @param  ProgramPictureRecord  $picture  The picture, saved.
     * @param  string  $url  The URL of its read.
     */
    public static function of(ProgramPictureRecord $picture, string $url): self
    {
        return new self($picture->publicId(), $url, $picture->width, $picture->height);
    }
}
