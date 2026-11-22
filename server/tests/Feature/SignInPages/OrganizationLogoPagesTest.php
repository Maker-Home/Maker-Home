<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Models\Files\StoredFile;
use App\Models\System\OrganizationLogo;
use App\Services\System\OrganizationLogos;
use App\Support\Files\FileRefused;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The sign-in pages draw the organization's logo (docs/design.md OPS-9): where there is one, the card is
 * headed by it, read from the server's own public address, with the name as its text alternative; where
 * there is none, by the name. On a local disk store of files of the test's own; the test leaves no logo
 * behind, since the run's database is shared by the tests after it.
 */
final class OrganizationLogoPagesTest extends SignInPagesTestCase
{
    use LocalStorageInTest;

    protected PublicIdGenerator $ids;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->settings->set(SystemSettings::ORGANIZATION_NAME, 'A Sample Workshop Of Its Own');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->app->make(OrganizationLogos::class)->remove();
        parent::tearDown();
    }

    public function test_the_pages_draw_the_logo_with_the_name_as_its_text_and_the_name_where_there_is_none(): void
    {
        $page = (string) $this->browse('GET', '/signIn')->assertStatus(200)->getContent();
        $this->assertStringContainsString('data-testid="organization">A Sample Workshop Of Its Own</p>', $page);
        $this->assertStringNotContainsString('mh-sign-in-logo', $page);

        $logo = $this->logo();
        $this->cookie = null;
        $page = (string) $this->browse('GET', '/signIn')->assertStatus(200)->getContent();

        $this->assertStringContainsString('<img class="mh-sign-in-logo" src="/api/v1/organization/logos/'.$logo->public_id.'" alt="A Sample Workshop Of Its Own" width="24" height="10"', $page);
        $this->assertStringNotContainsString('data-testid="organization">', $page, 'The logo stands in the name\'s place.');
    }

    /**
     * Set a logo of 24 by 10 pixels.
     */
    private function logo(): OrganizationLogo
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 24, 10, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 24), 10))).$chunk('IEND', '');
        $file = new \SplFileObject('php://memory', 'w+');
        $file->fwrite($bytes);
        $file->rewind();
        $set = $this->app->make(OrganizationLogos::class)->set($file);
        $this->assertNotInstanceOf(FileRefused::class, $set);
        $this->assertNotInstanceOf(Refusal::class, $set);
        $this->assertInstanceOf(StoredFile::class, $set[1]);

        return $set[0];
    }
}
