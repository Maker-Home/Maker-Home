<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Http\Controllers\Public\Organization\ShowOrganizationLogoIcon;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\Filesystem as LocalFiles;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\TestCase;

/**
 * The installed portal's icon made from the organization's logo (docs/design.md POR-2), at its address
 * beside the logo's: a square PNG of the size asked, answered to anyone with no session and kept for a
 * year, made once and then read from the frontend's storage with no second call to the API; an unknown
 * logo and a size not made are not found. The frontend's own transport is used whole, over a faked HTTP
 * client, which counts the calls. The two tests that draw an icon need GD, which the PHP image has, so on a
 * machine whose PHP lacks it they are skipped, not failed.
 */
final class OrganizationLogoIconTest extends TestCase
{
    /** The folder this test's icons are kept in. */
    private string $folder;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/portalIcons'.bin2hex(random_bytes(6));
        $this->app->when(ShowOrganizationLogoIcon::class)->needs(Filesystem::class)->give(
            fn (): Filesystem => $this->app->make(FilesystemManager::class)->build(['driver' => 'local', 'root' => $this->folder]),
        );
        Http::fake(static function (SentRequest $sent): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);
            foreach (['wide' => [400, 100], 'tall' => [100, 400]] as $logo => [$width, $height]) {
                if (str_ends_with($path, '/organization/logos/'.A::id($logo))) {
                    return Http::response(self::logo($width, $height), 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="logo.png"']);
                }
            }

            return Http::response(A::refusal('notFound', 'There is no such logo.'), 404);
        });
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new LocalFiles)->deleteDirectory($this->folder);
        parent::tearDown();
    }

    /**
     * Ask for an icon at its public address.
     *
     * @param  string  $logo  The logo's id's word.
     * @param  string  $size  The size, as the address names it.
     * @return TestResponse<Response>
     */
    private function icon(string $logo, string $size): TestResponse
    {
        return $this->get('/organization/logos/'.A::id($logo).'/icon/'.$size.'.png');
    }

    #[RequiresPhpExtension('gd')]
    public function test_each_size_is_a_square_png_of_that_size_from_a_wide_logo_and_a_tall_one_kept_for_a_year_with_no_cookie(): void
    {
        foreach (['wide', 'tall'] as $logo) {
            foreach ([['192', 192], ['512', 512], ['512-maskable', 512], ['180', 180]] as [$size, $side]) {
                $response = $this->icon($logo, $size)->assertOk();

                $response->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
                $this->assertSame([$side, $side, IMAGETYPE_PNG], array_slice((array) getimagesizefromstring((string) $response->getContent()), 0, 3), $logo.' '.$size);
                $this->assertSame([], $response->headers->getCookies(), 'The answer starts no session and sets no cookie.');
            }
        }
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }

    #[RequiresPhpExtension('gd')]
    public function test_a_second_request_is_read_from_storage_and_asks_the_api_nothing(): void
    {
        $first = (string) $this->icon('wide', '192')->assertOk()->getContent();
        $second = (string) $this->icon('wide', '192')->assertOk()->getContent();

        $this->assertSame($first, $second);
        Http::assertSentCount(1);
        $this->assertFileExists($this->folder.'/'.A::id('wide').'/192.png');
    }

    public function test_an_unknown_logo_and_a_size_not_made_are_not_found_and_nothing_is_kept(): void
    {
        $unknown = $this->icon('earlierLogo', '192')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $size = $this->icon('wide', '256')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame('', $unknown->getContent());
        $this->assertSame('', $size->getContent());
        $this->assertSame([], $size->headers->getCookies(), 'A size not made opens no session either.');
        Http::assertSentCount(1);
        $this->assertDirectoryDoesNotExist($this->folder.'/'.A::id('earlierLogo'));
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
        ob_start();
        imagepng($logo);

        return (string) ob_get_clean();
    }
}
