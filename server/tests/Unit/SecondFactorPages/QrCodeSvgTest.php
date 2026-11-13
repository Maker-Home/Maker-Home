<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactorPages;

use App\Support\SecondFactorPages\QrCodeSvg;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use PHPUnit\Framework\TestCase;

/**
 * The QR code an authenticator app scans (docs/design.md SEC-2, SEC-18): drawn as one inline SVG path of
 * every dark module, with the standard quiet zone, in the text's own colour, with no style attribute, no
 * colour of its own and no script, and with its label escaped.
 */
final class QrCodeSvgTest extends TestCase
{
    /** A sample authenticator app's address. */
    private const string ADDRESS = 'otpauth://totp/Sample%20Organization:Sample%20Person?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=Sample%20Organization';

    public function test_every_dark_module_is_drawn_inside_the_quiet_zone_and_nothing_else(): void
    {
        $matrix = Encoder::encode(self::ADDRESS, ErrorCorrectionLevel::M())->getMatrix();
        $dark = [];
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $dark[] = 'M'.($x + 4).' '.($y + 4).'h1v1h-1z';
                }
            }
        }

        $svg = QrCodeSvg::of(self::ADDRESS, 'A code to scan')->markup;

        $this->assertSame(1, preg_match('#^<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 (\d+) \1" [^>]*><path fill="currentColor" d="([^"]+)"/></svg>$#', $svg, $found));
        $this->assertSame($matrix->getWidth() + 8, (int) ($found[1] ?? ''));
        $this->assertSame(implode('', $dark), ($found[2] ?? ''));
        $this->assertStringStartsWith('M4 4h1v1h-1z', ($found[2] ?? ''), 'The finder pattern\'s corner sits inside the quiet zone.');
    }

    public function test_it_carries_no_style_no_colour_of_its_own_and_no_script_and_escapes_its_label(): void
    {
        $svg = QrCodeSvg::of(self::ADDRESS, 'A "code" <to> scan')->markup;

        $this->assertStringNotContainsString('style', $svg);
        $this->assertStringNotContainsString('script', $svg);
        $this->assertStringNotContainsString('#', $svg);
        $this->assertStringContainsString('aria-label="A &quot;code&quot; &lt;to&gt; scan"', $svg);
        $this->assertStringContainsString('role="img"', $svg);
    }
}
