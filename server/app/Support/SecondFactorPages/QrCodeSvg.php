<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * A QR code drawn by the server as an inline SVG image (docs/design.md SEC-2, SEC-18): what an
 * authenticator app scans to read a new secret. The modules are one black path on a white square that
 * fills the image, the standard quiet zone of four modules inside it, so the code reads dark on light in
 * the pages' dark theme as in any other, as scanners need. Both colours are `fill` attributes: the image
 * carries no `style` attribute and no script, so it is drawn under the pages' content security policy.
 * The QR library, required in its own name (composer.json), encodes the text; nothing else of it draws.
 */
final readonly class QrCodeSvg
{
    /** The quiet zone around the code, in modules, as the standard asks. */
    private const int QUIET_ZONE = 4;

    /** The size the image is drawn at, in pixels, on each side. */
    private const int SIZE = 240;

    /**
     * @param  string  $markup  The `<svg>` element.
     */
    private function __construct(public string $markup) {}

    /**
     * The QR code of a text.
     *
     * @param  string  $text  What the code holds, such as an authenticator app's address with its secret.
     * @param  string  $label  What the image is, for a person who cannot see it.
     */
    public static function of(#[\SensitiveParameter] string $text, string $label): self
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $width = $matrix->getWidth();
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M'.($x + self::QUIET_ZONE).' '.($y + self::QUIET_ZONE).'h1v1h-1z';
                }
            }
        }
        $side = $width + 2 * self::QUIET_ZONE;

        return new self(sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" width="%2$d" height="%2$d" role="img" aria-label="%3$s" shape-rendering="crispEdges"><rect width="%1$d" height="%1$d" fill="white"/><path fill="black" d="%4$s"/></svg>',
            $side,
            self::SIZE,
            htmlspecialchars($label, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $path,
        ));
    }
}
