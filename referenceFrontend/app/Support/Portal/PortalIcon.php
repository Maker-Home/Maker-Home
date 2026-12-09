<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\PortalIconSize;

/**
 * The installed portal's icon made from the organization's logo (docs/design.md POR-2): the logo, scaled to
 * fit and centred, on a square filled with the kit's light surface colour ({@see PortalShell::LIGHT_SURFACE}),
 * the logo's transparency laid over the fill, as a PNG with no transparency of its own. It reads the logo's
 * bytes and gives the icon's bytes, and keeps nothing. GD decodes a PNG, a JPEG or a WebP, the three types a
 * logo may be; anything else is no icon.
 */
final readonly class PortalIcon
{
    /** The types of picture a logo may be, as getimagesize() names them. */
    private const array LOGO_TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];

    /**
     * The icon of one size.
     *
     * @param  string  $logo  The logo's bytes.
     * @param  PortalIconSize  $size  The icon's size.
     * @return ?string The icon's PNG bytes; null where the bytes are no PNG, JPEG or WebP GD can decode.
     */
    public function draw(string $logo, PortalIconSize $size): ?string
    {
        $source = self::decoded($logo);
        if ($source === null) {
            return null;
        }
        $side = $size->side();
        $canvas = imagecreatetruecolor($side, $side);
        imagefill($canvas, 0, 0, (int) hexdec(ltrim(PortalShell::LIGHT_SURFACE, '#')));
        imagealphablending($canvas, true);

        $width = imagesx($source);
        $height = imagesy($source);
        $box = $side * $size->logoShare();
        $scale = min($box / $width, $box / $height);
        $drawnWidth = max(1, (int) floor($width * $scale));
        $drawnHeight = max(1, (int) floor($height * $scale));
        imagecopyresampled($canvas, $source, intdiv($side - $drawnWidth, 2), intdiv($side - $drawnHeight, 2), 0, 0, $drawnWidth, $drawnHeight, $width, $height);

        $stream = fopen('php://memory', 'r+b');
        if ($stream === false || ! imagepng($canvas, $stream)) {
            return null;
        }
        rewind($stream);
        $bytes = stream_get_contents($stream);
        fclose($stream);

        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /**
     * The logo as GD holds it, in true colour with its transparency.
     *
     * @param  string  $logo  The logo's bytes.
     * @return ?\GdImage Null where the bytes are no picture of a logo's type, or GD cannot decode them.
     */
    private static function decoded(string $logo): ?\GdImage
    {
        set_error_handler(static fn (): bool => true);
        try {
            $size = $logo === '' ? false : getimagesizefromstring($logo);
            if ($size === false || ! in_array($size[2], self::LOGO_TYPES, true)) {
                return null;
            }
            $image = imagecreatefromstring($logo);
        } finally {
            restore_error_handler();
        }
        if ($image === false) {
            return null;
        }
        imagepalettetotruecolor($image);

        return $image;
    }
}
