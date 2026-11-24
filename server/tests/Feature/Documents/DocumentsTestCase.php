<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Documents\AddDocumentFileRequest;
use App\Http\Requests\Documents\ChangeDocumentRequest;
use App\Http\Requests\Documents\CreateDocumentRequest;
use App\Http\Requests\Documents\PublishDocumentVersionRequest;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Documents\DocumentBook;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Permissions\RoleService;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\DocumentFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the documents part's integration and operation tests, on the memberships part's base: a person
 * acting, every setting at its default as values a test can change, real callers and the real permission
 * function over real roles, standing and sets of people. Each test keeps files through a copy of the local
 * disk plugin of its own, writing to a folder of its own, turned on and named in the settings.
 */
abstract class DocumentsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateDocumentRequest::class, ChangeDocumentRequest::class, PublishDocumentVersionRequest::class, AddDocumentFileRequest::class];

    protected DocumentFixture $documents;

    /** The folder the test's copy of the local disk plugin keeps its files in. */
    protected string $storageFolder;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(FilesSettings::PLUGIN, $this->placeStorage()->id->value);
        $this->documents = $this->app->make(DocumentFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the documents' form requests after it.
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
     * Publish a version of a document through the operation, under an idempotency key of its own, with the
     * document's tag as the caller reads it now, unless the headers name one.
     *
     * @param  string  $documentPath  The document's path, `/api/v1/documents/{id}`.
     * @param  array<string, mixed>  $body  The text.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    protected function publish(string $documentPath, array $body, array $headers): TestResponse
    {
        $headers = isset($headers['If-Match']) ? $headers : $this->withTagOf($documentPath, $headers);

        return $this->callOperation('POST', $documentPath.'/versions', $body, [...$headers, 'Idempotency-Key' => 'version-'.bin2hex(random_bytes(8))]);
    }

    /**
     * The version a document stands at.
     *
     * @param  Document  $document  The document.
     */
    protected function current(Document $document): DocumentVersion
    {
        return $this->app->make(DocumentBook::class)->current($document);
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
        return DocumentFixture::PNG.random_bytes(600);
    }

    /**
     * How many rows a table holds for a document.
     *
     * @param  string  $table  The table.
     * @param  int  $documentKey  The document's row key.
     */
    protected function rowsOf(string $table, int $documentKey): int
    {
        return DB::table($table)->where('document_id', $documentKey)->count();
    }

    /**
     * A role of this test's own that gives nothing.
     */
    protected function role(): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Readers '.$this->ids->next()->value, new AreaLevels($levels), []));
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    protected function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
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
        $this->storageFolder = $folder;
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
