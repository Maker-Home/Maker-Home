<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Contract\StringFormat;
use App\Models\Items\ItemPicture as ItemPictureRecord;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A picture of an item, as the API gives it (SVC-1, POR-20, SEC-17): the URL of its read, with
 * its id, and its width and height, as its header gave them. Its bytes never change under its id, so a
 * changed picture is a new URL.
 */
#[Example(['id' => 'Bs5kD8tL', 'url' => 'https://server.example.org/api/v1/items/Lt4wQ9zN/pictures/Bs5kD8tL', 'width' => 1200, 'height' => 800])]
final readonly class ItemPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readItemPicture` for it, which gives it to anyone.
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
     * @param  ItemPictureRecord  $picture  The picture, saved.
     * @param  string  $url  The URL of its read.
     */
    public static function of(ItemPictureRecord $picture, string $url): self
    {
        return new self($picture->publicId(), $url, $picture->width, $picture->height);
    }
}
