<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The picture of an event a listing carries (docs/design.md EVT-38): an address anyone can read it at, on
 * the frontend, its media type, and its width and height in pixels. Its bytes never change under its
 * address: a picture set in place of another has another address, so a place may keep it by its address.
 */
final readonly class EventListingPicture
{
    /**
     * @param  string  $address  Where anyone can read it.
     * @param  string  $mediaType  Its media type, such as `image/png`.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     *
     * @throws PluginNonsense When the address is empty, or the width or height is not above nought.
     */
    public function __construct(
        public string $address,
        public string $mediaType,
        public int $width,
        public int $height,
    ) {
        if (trim($address) === '' || $width < 1 || $height < 1) {
            throw new PluginNonsense('A listing\'s picture has an address, a width and a height.');
        }
    }
}
