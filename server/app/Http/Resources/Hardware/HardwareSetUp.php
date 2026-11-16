<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Hardware\SetUpStarted;
use App\Support\SecondFactorPages\QrCodeSvg;

/**
 * A set-up code just made for a piece of hardware (docs/design.md R586, LOG-3): the one answer that ever
 * carries it, as text and as a QR image that holds exactly that text, to show on a screen and hold up to
 * the reader. The server keeps neither: the image is drawn as the answer is made.
 */
final readonly class HardwareSetUp
{
    /** What the image is, for a person who cannot see it. */
    private const string IMAGE_LABEL = 'A set-up code to hold up to the reader';

    /**
     * @param  string  $code  The code: `mhs_` and 12 characters of 2 to 9 and the upper-case letters but I, L, O and U. It works once, until expiresAt, and a code made later takes its place. Shown this once and never again.
     * @param  \DateTimeInterface  $expiresAt  When it stops working: ten minutes after it was made.
     * @param  string  $qrCode  The same code as a QR image, an `<svg>` element with no script and no `style` attribute, holding exactly the code's text and nothing around it. Shown this once and never again.
     */
    public function __construct(
        #[\SensitiveParameter] public string $code,
        public \DateTimeInterface $expiresAt,
        #[\SensitiveParameter] public string $qrCode,
    ) {}

    /**
     * The answer for a code just made.
     *
     * @param  SetUpStarted  $started  The code and its end.
     */
    public static function of(SetUpStarted $started): self
    {
        $text = $started->code->text();

        return new self($text, $started->expiresAt, self::imageOf($text));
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
