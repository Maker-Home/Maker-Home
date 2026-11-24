<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Http\Requests\People\ChangeProfileFieldRequest;
use App\Http\Requests\People\CreateProfileFieldRequest;
use App\Http\Requests\People\SetPersonPhotoRequest;
use App\Http\Requests\People\SetPersonPrivatePhotoRequest;
use App\Http\Requests\People\SetPersonProfileFieldsRequest;
use App\Http\Requests\WebsiteDirectory\ChangeWebsiteDirectoryListingRequest;
use App\Http\Requests\WebsiteDirectory\SearchWebsiteDirectoryRequest;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\People\PersonPhotos;
use App\Services\People\ProfileFields;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewProfileField;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use App\Support\WebsiteDirectory\ListingChoices;
use App\Support\WebsiteDirectory\WebsiteDirectorySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the person profile part's tests, on the memberships part's base: real callers and the real
 * permission function, a person acting, every setting at its default as values a test can change but
 * the searches a member may make a minute, which stand high so that a test's own searches pass, and a
 * local disk store of the test's own, in use and named in the settings, for photos. A test makes its own
 * fields, under keys of its own, and its own people, so it reads only what it made.
 */
abstract class PersonProfileTestCase extends MembershipsTestCase
{
    /** A PNG's first bytes, its signature and the start of its header, with no width or height to read. */
    protected const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateProfileFieldRequest::class, ChangeProfileFieldRequest::class, SetPersonProfileFieldsRequest::class, SetPersonPhotoRequest::class, SetPersonPrivatePhotoRequest::class, ChangeWebsiteDirectoryListingRequest::class, SearchWebsiteDirectoryRequest::class];

    protected ProfileFields $fields;

    protected WebsiteDirectoryListings $websiteDirectory;

    /** The folder of plugins the test's store of files is read from, for a process of its own to read too. */
    protected string $pluginRoot;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(FilesSettings::PLUGIN, $this->placeStorage()->id->value);
        // Searches are counted by a setting of their own; a test of that count sets it lower.
        $this->settings->set(WebsiteDirectorySettings::SEARCHES_PER_MINUTE, 1000);
        $this->fields = $this->app->make(ProfileFields::class);
        $this->websiteDirectory = $this->app->make(WebsiteDirectoryListings::class);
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
     * @param  bool  $inWebsiteDirectory  Whether a member may show a value of it in the website directory.
     * @param  ProfileFieldType  $type  Its type.
     * @param  ?list<string>  $choices  Its choices, for a type that has them.
     */
    protected function field(ProfileFieldVisibility $visibility = ProfileFieldVisibility::Profile, bool $inWebsiteDirectory = true, ProfileFieldType $type = ProfileFieldType::Text, ?array $choices = null): ProfileField
    {
        $made = $this->fields->create(new NewProfileField('field'.bin2hex(random_bytes(5)), 'A sample field', $visibility, $inWebsiteDirectory, $type, $choices));
        $this->assertInstanceOf(ProfileField::class, $made);

        return $made;
    }

    /**
     * Set a person's value of a field through the service, as one who sees every class.
     *
     * @param  Person  $person  The person.
     * @param  ProfileField  $field  The field.
     * @param  string|int|float|bool|list<string>|null  $value  The value in its type's form; null clears it.
     */
    protected function setValue(Person $person, ProfileField $field, string|int|float|bool|array|null $value): void
    {
        $set = $this->fields->set($person, [new ProfileFieldValueToSet($field->key, $value)], [$field->visibility->visibilityClass()]);
        $this->assertTrue($set);
    }

    /**
     * Make a person's choices for the website directory through the service.
     *
     * @param  Person  $person  The person.
     * @param  ListingChoices  $choices  The choices.
     */
    protected function choose(Person $person, ListingChoices $choices): void
    {
        $this->assertInstanceOf(ListingChoices::class, $this->websiteDirectory->choose($person, $choices));
    }

    /**
     * Keep a photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @return string The photo's bytes.
     */
    protected function photo(Person $person): string
    {
        $bytes = self::png(3, 2).random_bytes(1500);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $kept = DB::transaction(fn (): StoredFile|FileRefused|Refusal => $this->app->make(PersonPhotos::class)->put($person, $file));
        $this->assertInstanceOf(StoredFile::class, $kept);

        return $bytes;
    }

    /**
     * A PNG picture of a width and height: its signature, its header, its pixels and its end. A picture
     * of more than a million pixels carries none, as only its header is read here.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    protected static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $pixels = (string) gzcompress($width * $height > 1_000_000 ? '' : str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', $pixels).$chunk('IEND', '');
    }

    /**
     * The start of a JPEG picture of a width and height, as a camera writes one: its start, its JFIF
     * segment, and the frame's header that gives the width and height, then its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    protected static function jpeg(int $width, int $height): string
    {
        return "\xFF\xD8\xFF\xE0".pack('n', 16)."JFIF\0\x01\x01\0\0\x01\0\x01\0\0"
            ."\xFF\xC0".pack('n', 17)."\x08".pack('nn', $height, $width)."\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00\xFF\xD9";
    }

    /**
     * A WebP picture's header of a width and height, in its extended form.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    protected static function webp(int $width, int $height): string
    {
        $header = 'VP8X'.pack('V', 10)."\0\0\0\0".substr(pack('V', $width - 1), 0, 3).substr(pack('V', $height - 1), 0, 3);

        return 'RIFF'.pack('V', 4 + strlen($header)).'WEBP'.$header;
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
        $this->pluginRoot = $root;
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
}
