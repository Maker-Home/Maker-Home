<?php

declare(strict_types=1);

namespace App\Http\Resources\PrintedCodes;

use App\Support\PrintedCodes\PrintedCodeMade;
use App\Support\SecondFactorPages\QrCodeSvg;

/**
 * A printed code just made, with the code itself (docs/design.md ACC-4, LOG-3): the one answer that ever
 * carries it, as text and as a QR image to print. The server keeps neither.
 */
final readonly class MadePrintedCode
{
    /** What the image is, for a person who cannot see it. */
    private const string IMAGE_LABEL = 'A printed code to scan at a reader';

    /**
     * @param  PrintedCode  $printedCode  The code's record.
     * @param  string  $code  The code: `mhc_` and 43 letters and digits, 256 random bits. Shown this once and never again.
     * @param  string  $qrCode  The same code as a QR image, an `<svg>` element with no script and no `style` attribute. Shown this once and never again.
     */
    public function __construct(
        public PrintedCode $printedCode,
        #[\SensitiveParameter] public string $code,
        #[\SensitiveParameter] public string $qrCode,
    ) {}

    /**
     * The answer for a code just made.
     *
     * @param  PrintedCodeMade  $made  The code and its text.
     */
    public static function of(PrintedCodeMade $made): self
    {
        $text = $made->text->text();

        return new self(PrintedCode::of($made->code), $text, self::imageOf($text));
    }

    /**
     * The QR image of a code's text, exactly as this answer draws it.
     *
     * @param  string  $text  The code's text.
     */
    public static function imageOf(#[\SensitiveParameter] string $text): string
    {
        return QrCodeSvg::of($text, self::IMAGE_LABEL)->markup;
    }
}
