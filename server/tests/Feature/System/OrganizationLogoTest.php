<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Settings\SetOrganizationLogoRequest;
use App\Services\System\OrganizationLogos;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\StaticSettings;

/**
 * The organization's logo (docs/design.md OPS-9, SEC-17): set and removed by whoever changes the settings,
 * read by anyone with no credential, one at most, an earlier id not found; an SVG and a file past the limit
 * refused; the organization's read names it. On a local disk store of files of the test's own; every test
 * leaves no logo behind, since the run's database is shared by the tests after it.
 */
final class OrganizationLogoTest extends SystemTestCase
{
    use LocalStorageInTest;

    protected StaticSettings $settings;

    /** @var array<string, string> */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        [, $this->admin] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->app->make(OrganizationLogos::class)->remove();
        parent::tearDown();
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the logo's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->app->forgetInstance(SetOrganizationLogoRequest::class);

        return $response;
    }

    public function test_a_logo_set_is_read_by_anyone_and_named_by_the_organizations_read(): void
    {
        $bytes = self::png(40, 12);

        $answer = $this->set($bytes)->assertStatus(200);

        $logo = ['type' => 'png', 'sizeBytes' => strlen($bytes), 'width' => 40, 'height' => 12];
        $id = (string) $answer->json('logo.id');
        $this->assertSame(['id' => $id, ...$logo], self::withoutTags((array) $answer->json('logo')), 'The answer is the organization, naming the logo.');
        $this->assertSame(['id' => $id, ...$logo], self::withoutTags((array) $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json('logo')));
        $this->assertSame($bytes, $this->callOperation('GET', '/api/v1/organization/logos/'.$id)->assertStatus(200)->streamedContent(), 'Read with no credential.');
    }

    public function test_a_second_logo_leaves_one_and_the_earlier_id_is_not_found(): void
    {
        $earlier = (string) $this->set(self::png(4, 4))->assertStatus(200)->json('logo.id');

        $later = (string) $this->set(self::png(6, 3))->assertStatus(200)->json('logo.id');

        $this->assertNotSame($earlier, $later);
        $this->assertSame(1, DB::table('organization_logos')->count());
        $this->assertSame(1, DB::table('stored_files')->where('purpose', OrganizationLogos::PURPOSE)->count(), 'The earlier file went with it.');
        $this->callOperation('GET', '/api/v1/organization/logos/'.$earlier)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/organization/logos/'.$later)->assertStatus(200);
    }

    public function test_a_logo_removed_is_gone_and_the_organizations_read_leaves_it_out(): void
    {
        $id = (string) $this->set(self::png(4, 4))->assertStatus(200)->json('logo.id');

        $this->callOperation('DELETE', '/api/v1/organization/logo', headers: $this->admin)->assertStatus(204);

        $this->callOperation('GET', '/api/v1/organization/logos/'.$id)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonMissingPath('logo');
        $this->callOperation('DELETE', '/api/v1/organization/logo', headers: $this->admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_an_svg_and_a_file_past_the_limit_are_refused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';

        $this->set($svg, 'image/svg+xml')->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->set(self::png(4, 4).str_repeat("\0", OrganizationLogos::MAX_BYTES))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->assertSame(0, DB::table('organization_logos')->count(), 'Nothing was kept.');
    }

    public function test_a_caller_who_does_not_change_the_settings_is_refused(): void
    {
        [, $member] = $this->person([Permission::SystemSettingView]);

        $this->set(self::png(4, 4), headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/organization/logo', headers: $member)->assertStatus(403);
        $this->assertSame(0, DB::table('organization_logos')->count());
    }

    /**
     * Set the logo.
     *
     * @param  string  $bytes  The file's bytes.
     * @param  string  $type  What it is said to be.
     * @param  ?array<string, string>  $headers  Who asks; null for the admin.
     * @return TestResponse<Response>
     */
    private function set(string $bytes, string $type = 'image/png', ?array $headers = null): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/organization/logo', $bytes, $type, $headers ?? $this->admin);
    }

    /**
     * A PNG picture of a width and height: its signature, its header, its pixels and its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $pixels = (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', $pixels).$chunk('IEND', '');
    }
}
