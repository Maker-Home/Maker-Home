<?php

declare(strict_types=1);

namespace Tests\Feature\Directory;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Enums\People\ProfileFieldVisibility;
use App\Http\Requests\Directory\ChangeDirectoryListingRequest;
use App\Http\Requests\Directory\ChangeProfileFieldRequest;
use App\Http\Requests\Directory\CreateProfileFieldRequest;
use App\Http\Requests\Directory\PutPersonPhotoRequest;
use App\Http\Requests\Directory\SearchDirectoryRequest;
use App\Http\Requests\Directory\SetPersonProfileFieldsRequest;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Services\Directory\DirectoryListings;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\People\PersonPhotos;
use App\Services\People\ProfileFields;
use App\Support\Directory\ListingChoices;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewProfileField;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the directory part's tests, on the memberships part's base: real callers and the real
 * permission function, a person acting, every setting at its default as values a test can change, and a
 * local disk store of the test's own, in use and named in the settings, for photos. A test makes its own
 * fields, under keys of its own, and its own people, so it reads only what it made.
 */
abstract class DirectoryTestCase extends MembershipsTestCase
{
    /** A PNG's first bytes. */
    protected const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateProfileFieldRequest::class, ChangeProfileFieldRequest::class, SetPersonProfileFieldsRequest::class, PutPersonPhotoRequest::class, ChangeDirectoryListingRequest::class, SearchDirectoryRequest::class];

    protected ProfileFields $fields;

    protected DirectoryListings $directory;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(FilesSettings::PLUGIN, $this->placeStorage()->id->value);
        $this->fields = $this->app->make(ProfileFields::class);
        $this->directory = $this->app->make(DirectoryListings::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the tag's form requests after it.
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
        $this->forgetRequests();

        return $response;
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the tag's form requests after it.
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
        $this->forgetRequests();
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A field made through the service, under a key of its own.
     *
     * @param  ProfileFieldVisibility  $visibility  Who sees a value of it.
     * @param  bool  $inDirectory  Whether a member may show a value of it in the directory.
     */
    protected function field(ProfileFieldVisibility $visibility = ProfileFieldVisibility::Profile, bool $inDirectory = true): ProfileField
    {
        $made = $this->fields->create(new NewProfileField('field'.bin2hex(random_bytes(5)), 'A sample field', $visibility, $inDirectory));
        $this->assertInstanceOf(ProfileField::class, $made);

        return $made;
    }

    /**
     * Set a person's value of a field through the service, as one who sees every class.
     *
     * @param  Person  $person  The person.
     * @param  ProfileField  $field  The field.
     * @param  ?string  $value  The value; null clears it.
     */
    protected function setValue(Person $person, ProfileField $field, ?string $value): void
    {
        $set = $this->fields->set($person, [new ProfileFieldValueToSet($field->key, $value)], [$field->visibility->visibilityClass()]);
        $this->assertTrue($set);
    }

    /**
     * Make a person's choices for the directory through the service.
     *
     * @param  Person  $person  The person.
     * @param  ListingChoices  $choices  The choices.
     */
    protected function choose(Person $person, ListingChoices $choices): void
    {
        $this->assertInstanceOf(ListingChoices::class, $this->directory->choose($person, $choices));
    }

    /**
     * Keep a photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @return string The photo's bytes.
     */
    protected function photo(Person $person): string
    {
        $bytes = self::PNG.random_bytes(1500);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $kept = DB::transaction(fn (): StoredFile|FileRefused|Refusal => $this->app->make(PersonPhotos::class)->put($person, $file));
        $this->assertInstanceOf(StoredFile::class, $kept);

        return $bytes;
    }

    /**
     * A member in good standing, signed in with a token that carries their roles.
     *
     * @param  list<Permission>  $permissions  What their role gives; none for no role.
     * @param  int  $age  Their age.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function member(array $permissions = [], int $age = 34): array
    {
        $person = $this->people->withSignIn($age);
        $this->fixture->inGoodStanding(holder: $person);

        return $this->signedIn($permissions, TokenScope::Everything, $person);
    }

    /**
     * The path of a person's resource under `/people`.
     *
     * @param  Person  $person  The person.
     * @param  string  $tail  What follows the person's id.
     */
    protected function personPath(Person $person, string $tail): string
    {
        return '/api/v1/people/'.$person->public_id.'/'.$tail;
    }

    /**
     * Forget the tag's form requests, which the input step would hand the next call.
     */
    private function forgetRequests(): void
    {
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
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
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(StoredFiles::class);
        $this->app->forgetInstance(PersonPhotos::class);
        $this->app->forgetInstance(DirectoryListings::class);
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
}
