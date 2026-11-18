<?php

declare(strict_types=1);

namespace Tests\Feature\Pages;

use App\Enums\Integrations\PluginState;
use App\Http\Requests\Pages\AddPageFileRequest;
use App\Http\Requests\Pages\ChangePageRequest;
use App\Http\Requests\Pages\CreatePageRequest;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use Database\Fixtures\PageFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the pages part's integration and operation tests, on the memberships part's base: a person
 * acting, every setting at its default as values a test can change, real callers and the real permission
 * function over real roles, standing and sets of people. Each test keeps files through a copy of the local
 * disk plugin of its own, writing to a folder of its own, turned on and named in the settings.
 */
abstract class PagesTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreatePageRequest::class, ChangePageRequest::class, AddPageFileRequest::class];

    protected PageFixture $pages;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(FilesSettings::PLUGIN, $this->placeStorage()->id->value);
        $this->pages = $this->app->make(PageFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the pages' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->forgetFormRequests();

        return $response;
    }

    /**
     * Put a file's bytes on a page through the operation.
     *
     * @param  string  $uri  The file's path.
     * @param  string  $bytes  The file.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    protected function putFile(string $uri, string $bytes, array $headers): TestResponse
    {
        Once::flush();
        $response = $this->callOperationWithBody('PUT', $uri, $bytes, 'application/octet-stream', $headers);
        $this->forgetFormRequests();
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A person signed in with a membership of a standing, and the header that names them.
     *
     * @param  \Closure(): Membership  $membership  Makes the membership, held by the person.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function memberSignedIn(\Closure $membership): array
    {
        $made = $membership();
        $holder = $this->stored(Person::class)->whereKey($made->person_id)->firstOrFail();

        return $this->signedIn(person: $holder);
    }

    /**
     * A small picture of the test's own.
     */
    protected function picture(): string
    {
        return PageFixture::PNG.random_bytes(600);
    }

    /**
     * How many rows a table holds for a page.
     *
     * @param  string  $table  The table.
     * @param  int  $pageKey  The page's row key.
     */
    protected function rowsOf(string $table, int $pageKey): int
    {
        return DB::table($table)->where('page_id', $pageKey)->count();
    }

    /**
     * A copy of the local disk plugin under a name of its own, writing to a folder of the test's own,
     * turned on as an admin would.
     */
    private function placeStorage(): InstalledPlugin
    {
        $name = 'Disk'.$this->ids->next()->value;
        $root = $this->newFolder('plugins');
        $folder = $this->newFolder('files');
        mkdir($root.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(PluginFolders::class, new PluginFolders([$root], $this->app->make(LoggerInterface::class)));
        // The base's setUp may have made the registry already, with the application's own plugin folders.
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);

        return DB::transaction(function () use ($administration, $installed, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($installed, [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($changed, PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
    }

    /**
     * A new folder of the run's own, outside the application's folders.
     *
     * @param  string  $stem  Its name's stem.
     */
    private function newFolder(string $stem): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);

        return (string) realpath($folder);
    }

    /**
     * Forget the form requests a call bound, so the next call binds its own.
     */
    private function forgetFormRequests(): void
    {
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }
}
