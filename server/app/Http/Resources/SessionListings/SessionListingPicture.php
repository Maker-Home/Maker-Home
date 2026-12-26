<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionListings;

use App\Contracts\Capabilities\SessionListingPicture as ListingPicture;
use App\Enums\Contract\StringFormat;
use App\Support\Contract\Example;
use App\Support\Contract\Format;

/**
 * The picture a listing that waits to be posted by hand carries, as the API gives it (EVT-38): the URL of
 * it on the frontend, which anyone can read and a person downloads to post, its media type, and its width
 * and height in pixels.
 */
#[Example(['url' => 'https://frontend.example.org/listings/Vc9hM4pQ/picture.png', 'mediaType' => 'image/png', 'width' => 1200, 'height' => 630])]
final readonly class SessionListingPicture
{
    /**
     * @param  string  $url  Where anyone can read it.
     * @param  string  $mediaType  Its media type, such as `image/png`.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    public function __construct(
        #[Format(StringFormat::Uri)] public string $url,
        public string $mediaType,
        public int $width,
        public int $height,
    ) {}

    /**
     * The answer for a listing's picture.
     *
     * @param  ListingPicture  $picture  The picture.
     */
    public static function of(ListingPicture $picture): self
    {
        return new self($picture->url, $picture->mediaType, $picture->width, $picture->height);
    }
}
