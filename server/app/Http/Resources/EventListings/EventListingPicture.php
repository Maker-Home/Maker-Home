<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Contracts\Capabilities\EventListingPicture as ListingPicture;

/**
 * The picture a listing that waits to be posted by hand carries, as the API gives it (docs/design.md
 * EVT-38): the frontend's address of it, which anyone can read and a person downloads to post, its media
 * type, and its width and height in pixels.
 */
final readonly class EventListingPicture
{
    /**
     * @param  string  $address  Where anyone can read it.
     * @param  string  $mediaType  Its media type, such as `image/png`.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    public function __construct(
        public string $address,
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
        return new self($picture->address, $picture->mediaType, $picture->width, $picture->height);
    }
}
