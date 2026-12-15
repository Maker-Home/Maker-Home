<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The picture of a session a listing carries (docs/design.md EVT-38): the URL anyone can read it at, on the
 * frontend, its media type, and its width and height in pixels. Its bytes never change under its URL: a
 * picture set in place of another has another URL, so a place may keep it by its URL.
 */
final readonly class SessionListingPicture
{
    /**
     * @param  string  $url  Where anyone can read it.
     * @param  string  $mediaType  Its media type, such as `image/png`.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     *
     * @throws PluginNonsense When the URL is empty, or the width or height is not above nought.
     */
    public function __construct(
        public string $url,
        public string $mediaType,
        public int $width,
        public int $height,
    ) {
        if (trim($url) === '' || $width < 1 || $height < 1) {
            throw new PluginNonsense('A listing\'s picture has a URL, a width and a height.');
        }
    }
}
