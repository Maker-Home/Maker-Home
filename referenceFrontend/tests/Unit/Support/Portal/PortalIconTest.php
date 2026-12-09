<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Enums\PortalIconSize;
use App\Support\Portal\PortalIcon;
use App\Support\Portal\PortalShell;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The installed portal's icon made from the logo (docs/design.md POR-2): a square of the asked size on the
 * kit's light surface, the logo fitted inside the centred share of the side its size gives, its
 * transparency laid over the fill; bytes that are no logo GD can decode make no icon. The drawing needs GD,
 * which the PHP image has, so on a machine whose PHP lacks it the tests are skipped, not failed.
 */
#[RequiresPhpExtension('gd')]
final class PortalIconTest extends TestCase
{
    public function test_a_wide_logo_is_fitted_across_the_centred_84_percent_on_the_light_surface(): void
    {
        $icon = self::read((new PortalIcon)->draw(self::logo(400, 100), PortalIconSize::Small));

        $this->assertSame([192, 192], [imagesx($icon), imagesy($icon)]);
        [$left, $top, $right, $bottom] = self::logoBounds($icon);
        $this->assertEqualsWithDelta(192 * 0.08, $left, 1.0);
        $this->assertEqualsWithDelta(192 * 0.92, $right + 1, 1.0);
        $this->assertEqualsWithDelta(96, ($top + $bottom + 1) / 2, 1.0, 'The logo stands in the middle.');
        $this->assertSame(self::fill(), imagecolorat($icon, 0, 0) & 0xFFFFFF);
    }

    public function test_a_tall_logo_is_fitted_down_the_centred_84_percent(): void
    {
        $icon = self::read((new PortalIcon)->draw(self::logo(100, 400), PortalIconSize::Touch));

        $this->assertSame([180, 180], [imagesx($icon), imagesy($icon)]);
        [$left, $top, $right, $bottom] = self::logoBounds($icon);
        $this->assertEqualsWithDelta(180 * 0.08, $top, 1.0);
        $this->assertEqualsWithDelta(180 * 0.92, $bottom + 1, 1.0);
        $this->assertEqualsWithDelta(90, ($left + $right + 1) / 2, 1.0);
    }

    public function test_the_maskable_icons_logo_stands_inside_the_inner_56_percent(): void
    {
        $icon = self::read((new PortalIcon)->draw(self::logo(400, 100), PortalIconSize::Maskable));

        $this->assertSame([512, 512], [imagesx($icon), imagesy($icon)]);
        [$left, $top, $right, $bottom] = self::logoBounds($icon);
        $inner = [512 * 0.22, 512 * 0.78];
        foreach ([$left, $top, $right + 1, $bottom + 1] as $edge) {
            $this->assertGreaterThanOrEqual($inner[0] - 1, $edge);
            $this->assertLessThanOrEqual($inner[1] + 1, $edge);
        }
        $this->assertEqualsWithDelta($inner[0], $left, 1.0, 'A wide logo spans the inner square.');
    }

    public function test_the_logos_transparency_shows_the_fill_and_the_icon_keeps_none_of_its_own(): void
    {
        $logo = imagecreatetruecolor(100, 100);
        imagesavealpha($logo, true);
        imagealphablending($logo, false);
        imagefill($logo, 0, 0, (int) imagecolorallocatealpha($logo, 0, 0, 0, 127));
        imagefilledrectangle($logo, 40, 40, 59, 59, (int) imagecolorallocate($logo, 200, 0, 0));

        $icon = self::read((new PortalIcon)->draw(self::png($logo), PortalIconSize::Large));

        $this->assertSame(self::fill(), imagecolorat($icon, 140, 140), 'A transparent corner of the logo shows the fill, opaque.');
        $this->assertSame(0xC80000, imagecolorat($icon, 256, 256) & 0xFFFFFF);
    }

    public function test_bytes_that_are_no_picture_make_no_icon(): void
    {
        $this->assertNull((new PortalIcon)->draw('not a picture', PortalIconSize::Small));
        $this->assertNull((new PortalIcon)->draw('', PortalIconSize::Small));
        $this->assertNull((new PortalIcon)->draw(substr(self::logo(40, 40), 0, 40), PortalIconSize::Small), 'A cut-off PNG.');
    }

    /**
     * A logo of one solid colour, as PNG bytes.
     *
     * @param  positive-int  $width  Its width in pixels.
     * @param  positive-int  $height  Its height in pixels.
     */
    private static function logo(int $width, int $height): string
    {
        $logo = imagecreatetruecolor($width, $height);
        imagefill($logo, 0, 0, (int) imagecolorallocate($logo, 0, 0, 200));

        return self::png($logo);
    }

    /**
     * A picture's PNG bytes.
     *
     * @param  \GdImage  $image  The picture.
     */
    private static function png(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * An icon's bytes, read back into GD.
     *
     * @param  ?string  $bytes  The icon's PNG bytes.
     */
    private static function read(?string $bytes): \GdImage
    {
        self::assertNotNull($bytes);
        self::assertSame("\x89PNG", substr($bytes, 0, 4));
        $image = imagecreatefromstring($bytes);
        self::assertInstanceOf(\GdImage::class, $image);

        return $image;
    }

    /**
     * The fill, as imagecolorat() reads it in true colour.
     */
    private static function fill(): int
    {
        return (int) hexdec(ltrim(PortalShell::LIGHT_SURFACE, '#'));
    }

    /**
     * The first and last column and row that hold anything but the fill.
     *
     * @param  \GdImage  $icon  The icon.
     * @return array{0: int, 1: int, 2: int, 3: int} Left, top, right and bottom, in pixels.
     */
    private static function logoBounds(\GdImage $icon): array
    {
        $fill = self::fill();
        $left = $top = PHP_INT_MAX;
        $right = $bottom = -1;
        for ($y = 0; $y < imagesy($icon); $y++) {
            for ($x = 0; $x < imagesx($icon); $x++) {
                if ((imagecolorat($icon, $x, $y) & 0xFFFFFF) !== $fill) {
                    $left = min($left, $x);
                    $right = max($right, $x);
                    $top = min($top, $y);
                    $bottom = max($bottom, $y);
                }
            }
        }

        return [$left, $top, $right, $bottom];
    }
}
