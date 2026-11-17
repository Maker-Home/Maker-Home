<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\IdentityChecks\IdentityDocumentKeep;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\IdentityChecks\RecordIdentityCheckRequest;
use App\Http\Requests\IdentityChecks\SetIdentityCheckImageRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Files\FilesSettings;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PeopleOperationsTestCase;

/**
 * The base of the identity checks part's tests, on the people operations' base: every step of the API
 * layer real, the real permission function, callers named by bearer token, every setting at its default.
 * A check made for setup is recorded through the part's own service. A test of images places a store of
 * files of its own ({@see keepImages()}).
 */
abstract class IdentityChecksTestCase extends PeopleOperationsTestCase
{
    /** The folder the test's store of files is read from, once {@see keepImages()} placed one. */
    protected string $pluginRoot = '';

    /** The folder the test's store of files writes to, once {@see keepImages()} placed one. */
    protected string $filesFolder = '';

    /**
     * Call an operation, as the base class does, forgetting the part's form requests after it.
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
        $this->app->forgetInstance(RecordIdentityCheckRequest::class);
        $this->app->forgetInstance(PagedListRequest::class);

        return $response;
    }

    /**
     * Keep images: the setting at `image`, and a copy of the local disk plugin under a name of its own,
     * writing to a folder of the test's own, turned on as an admin would.
     */
    protected function keepImages(): void
    {
        $this->settings->set(IdentityCheckSettings::DOCUMENT_KEEP, IdentityDocumentKeep::Image->value);
        $name = 'Disk'.$this->ids->next()->value;
        $root = $this->newFolder('plugins');
        $this->pluginRoot = $root;
        $this->filesFolder = $this->newFolder('files');
        mkdir($root.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(PluginFolders::class, new PluginFolders([$root], $this->app->make(LoggerInterface::class)));
        foreach ([PluginRegistry::class, StoredFiles::class, IdentityDocumentImages::class, PersonIdentityChecksInclude::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $folder = $this->filesFolder;
        $placed = $this->asSomeone(fn (): InstalledPlugin => DB::transaction(function () use ($administration, $installed, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($installed, [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($changed, PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));
        $this->settings->set(FilesSettings::PLUGIN, $placed->id->value);
    }

    /**
     * Put an image's bytes on a check through the operation.
     *
     * @param  IdentityCheck|string  $check  The check, or an id in its place.
     * @param  string  $bytes  The image.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    protected function putImage(IdentityCheck|string $check, string $bytes, array $headers): TestResponse
    {
        Once::flush();
        $response = $this->callOperationWithBody('PUT', $this->imageOf($check), $bytes, 'application/octet-stream', $headers);
        $this->app->forgetInstance(SetIdentityCheckImageRequest::class);

        return $response;
    }

    /**
     * The path of a check's image.
     *
     * @param  IdentityCheck|string  $check  The check, or an id in its place.
     */
    protected function imageOf(IdentityCheck|string $check): string
    {
        return '/api/v1/identityChecks/'.($check instanceof IdentityCheck ? $check->public_id : $check).'/image';
    }

    /**
     * A JPEG's first bytes, then a mark of the test's own that no other test writes, then random bytes.
     *
     * @param  string  $mark  The mark.
     */
    protected function jpeg(string $mark): string
    {
        return "\xFF\xD8\xFF\xE0".$mark.random_bytes(600);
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
     * A check recorded through the part's service.
     *
     * @param  Person  $person  Whose document it was.
     * @param  Person  $checkedBy  Who looked at it.
     * @param  IdentityDocumentType  $type  The type of document.
     */
    protected function checkOf(Person $person, Person $checkedBy, IdentityDocumentType $type = IdentityDocumentType::DrivingLicense): IdentityCheck
    {
        return $this->asSomeone(fn (): IdentityCheck => $this->app->make(IdentityChecks::class)->record($person, $type, $checkedBy));
    }

    /**
     * The path of a person's checks.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function checksOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/identityChecks';
    }

    /**
     * An integration key given some permissions.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    protected function key(array $permissions): array
    {
        $maker = $this->admin();
        $made = $this->asSomeone(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, $permissions, null, null, $maker->publicId())));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $made->key->publicId()));

        return ['Authorization' => 'Bearer '.$token];
    }
}
