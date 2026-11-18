<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\FieldsShownByRole;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\PluginState;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\Operations\KeepSamplePicture;
use Tests\Support\Api\Operations\ReadSamplePicture;
use Tests\Support\Api\Operations\TakeSampleForm;
use Tests\Support\Api\OwnPersonPermissionAnswer;
use Tests\Support\Api\RecordingFieldsShown;
use Tests\Support\Api\RecordingKeyVerifier;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\SeenFilesPermissionAnswer;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A file as an operation's body and as its answer, and a form as its body with one field in the query,
 * through the whole API layer (docs/design.md SEC-17, SEC-62, API-1; decisions 47 and 51 of the plan),
 * on sample operations that keep a person's picture through the stored files and read it back.
 *
 * A file sent with a person's token is kept as that person's doing; another person's id is answered not
 * found and keeps nothing; the file that leaves the layer is the file's bytes as an attachment, never
 * stored along the way, not to be sniffed and in a sandbox. A form is read as a form, its secret from the
 * query, and each field sent in the wrong place, or as JSON, is refused. A person's file is given only to
 * a caller who may see the class its purpose declares of that person, and a key's download of one is
 * recorded as an export of one person.
 */
final class FileAndFormBodiesTest extends ApiTestCase
{
    /** A PNG's first bytes. */
    private const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    private Person $owner;

    private Person $other;

    /** @var array<string, string> */
    private array $asOwner;

    private ScriptedCallerIdentifier $callers;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $settings);
        $this->app->make(FilePurposes::class)->declare(new FilePurpose(KeepSamplePicture::PURPOSE, Person::class, [StoredFileType::Png], 100_000, false, VisibilityClass::Profile));
        $settings->set(FilesSettings::PLUGIN, $this->placeStorage()->id->value);

        $people = $this->app->make(PersonFixture::class);
        [$this->owner, $this->other] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): array => [$people->person(), $people->person()]);
        $ids = $this->app->make(PublicIdGenerator::class);
        $callers = new ScriptedCallerIdentifier;
        $this->callers = $callers;
        $callers->accept('owner', new Caller(CredentialType::Token, $this->publicId($this->owner), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $this->app->instance(PermissionAnswer::class, new OwnPersonPermissionAnswer);
        $this->asOwner = ['Authorization' => 'Bearer owner'];

        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::put('/people/{personId}/samplePicture', KeepSamplePicture::class)->middleware([
                CheckPermission::using(Permission::MembersPersonUpdate),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
            ]);
            Route::get('/people/{personId}/samplePicture', ReadSamplePicture::class)->middleware([
                CheckPermission::using(Permission::MembersPersonView),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
            Route::post('/sampleForms', TakeSampleForm::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicWriting),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
            ]);
        });
    }

    public function test_a_file_sent_with_a_token_is_kept_as_that_persons_doing(): void
    {
        $picture = self::PNG.random_bytes(2000);

        $response = $this->callOperationWithBody('PUT', $this->picturePath($this->owner), $picture, 'image/gif', $this->asOwner)->assertStatus(200);

        $fileId = (string) $response->json('fileId');
        $this->assertSame(['png', strlen($picture)], [$response->json('type'), $response->json('sizeBytes')], 'Its type is read from its bytes, never from what it is said to be.');
        $entry = DB::table('audit_entries')->where('record_public_id', $fileId)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$this->owner->public_id, 'token'], [$entry->actor_person_id, $entry->credential_type]);
    }

    public function test_a_file_for_another_persons_record_is_not_found_and_keeps_nothing(): void
    {
        $this->callOperationWithBody('PUT', $this->picturePath($this->other), self::PNG.random_bytes(100), 'application/octet-stream', $this->asOwner)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame([], $this->app->make(StoredFiles::class)->of(KeepSamplePicture::PURPOSE, $this->other));
    }

    public function test_a_field_in_the_query_of_a_file_body_is_refused_and_a_file_its_purpose_does_not_take_is_refused(): void
    {
        $this->callOperationWithBody('PUT', $this->picturePath($this->owner).'?name=picture', self::PNG.random_bytes(100), 'application/octet-stream', $this->asOwner)
            ->assertStatus(400)->assertJsonPath('error.fields.name', 'The operation takes no such field.');
        $this->callOperationWithBody('PUT', $this->picturePath($this->owner), '%PDF-1.7 not a picture', 'image/png', $this->asOwner)
            ->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');

        $this->assertSame([], $this->app->make(StoredFiles::class)->of(KeepSamplePicture::PURPOSE, $this->owner));
    }

    public function test_a_file_that_arrived_shorter_than_its_stated_length_is_unavailable_and_keeps_nothing(): void
    {
        $picture = self::PNG.random_bytes(100);

        $this->callOperationWithBody('PUT', $this->picturePath($this->owner), $picture, 'application/octet-stream', [...$this->asOwner, 'Content-Length' => (string) (strlen($picture) + 5000)])
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->callOperationWithBody('PUT', $this->picturePath($this->owner), $picture, 'application/octet-stream', [...$this->asOwner, 'Content-Length' => (string) strlen($picture)])
            ->assertStatus(200);

        $this->assertCount(1, $this->app->make(StoredFiles::class)->of(KeepSamplePicture::PURPOSE, $this->owner), 'Only the file that arrived whole is kept.');
    }

    public function test_a_file_answered_leaves_the_layer_as_an_attachment_never_stored_nor_sniffed_and_in_a_sandbox(): void
    {
        $picture = self::PNG.random_bytes(3000);
        $this->callOperationWithBody('PUT', $this->picturePath($this->owner), $picture, 'application/octet-stream', $this->asOwner)->assertStatus(200);

        $response = $this->callOperation('GET', $this->picturePath($this->owner), headers: $this->asOwner)->assertStatus(200);

        $this->assertSame($picture, $response->streamedContent());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.png', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $this->assertSame(1, preg_match('/^[0-9A-Za-z]{22}$/', (string) $response->headers->get('MH-Request-Id')));
    }

    public function test_a_persons_file_is_given_only_where_its_class_is_seen_and_a_keys_download_of_one_is_an_export(): void
    {
        $seen = new SeenFilesPermissionAnswer([VisibilityClass::Name]);
        $this->app->instance(PermissionAnswer::class, $seen);
        $keyId = $this->app->make(PublicIdGenerator::class)->next();
        $this->callers->accept('key', new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        $keys = new RecordingKeyVerifier;
        $this->app->instance(IntegrationKeyVerifier::class, $keys);
        $shown = new RecordingFieldsShown;
        $this->app->instance(FieldsShownByRole::class, $shown);
        $picture = self::PNG.random_bytes(500);
        $this->callOperationWithBody('PUT', $this->picturePath($this->owner), $picture, 'application/octet-stream', $this->asOwner)->assertStatus(200);

        $this->callOperation('GET', $this->picturePath($this->owner), headers: ['Authorization' => 'Bearer key'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([[], []], [$keys->exports, $shown->told], 'A file not given is no export and shows nothing.');

        $seen->seen = [VisibilityClass::Profile];
        $response = $this->callOperation('GET', $this->picturePath($this->owner), headers: ['Authorization' => 'Bearer key'])->assertStatus(200);

        $this->assertSame($picture, $response->streamedContent());
        $this->assertCount(1, $keys->exports);
        $this->assertSame([$keyId->value, 1], [$keys->exports[0]['keyId'], $keys->exports[0]['peopleCount']]);
        $this->assertSame([[$this->owner->public_id, ['profile']]], $shown->told);
    }

    public function test_a_form_is_read_with_its_secret_from_the_query(): void
    {
        $this->callOperationWithBody('POST', '/api/v1/sampleForms?secret=s3cret', 'List-Unsubscribe=One-Click', 'application/x-www-form-urlencoded')
            ->assertStatus(200)->assertExactJson(['secret' => 's3cret', 'answer' => 'One-Click']);
    }

    public function test_a_form_sent_as_json_or_with_a_field_out_of_place_or_undeclared_is_refused(): void
    {
        $this->callOperation('POST', '/api/v1/sampleForms?secret=s3cret', ['List-Unsubscribe' => 'One-Click'])
            ->assertStatus(400)->assertJsonPath('error.devMessage', 'A body is a form, sent as application/x-www-form-urlencoded.');
        $this->callOperationWithBody('POST', '/api/v1/sampleForms', 'List-Unsubscribe=One-Click&secret=s3cret', 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJsonPath('error.fields.secret', 'The operation takes this field in its query, not in its body.');
        $this->callOperationWithBody('POST', '/api/v1/sampleForms?secret=s3cret&List-Unsubscribe=One-Click', '', 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJsonPath('error.fields.List-Unsubscribe', 'The operation takes no such field in its query: a field of the body is sent in the body.');
        $this->callOperationWithBody('POST', '/api/v1/sampleForms?secret=s3cret', 'List-Unsubscribe=One-Click&extra=1', 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJsonPath('error.fields.extra', 'The operation takes no such field.');
    }

    /**
     * The path of a person's sample picture.
     *
     * @param  Person  $person  The person.
     */
    private function picturePath(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/samplePicture';
    }

    /**
     * A person's public id, as a caller carries it.
     *
     * @param  Person  $person  The person.
     */
    private function publicId(Person $person): PublicId
    {
        $id = PublicId::fromText($person->public_id);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }

    /**
     * A copy of the local disk plugin under a name of its own, writing to a folder of the test's own,
     * turned on as an admin would.
     */
    private function placeStorage(): InstalledPlugin
    {
        $name = 'Disk'.$this->app->make(PublicIdGenerator::class)->next()->value;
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

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin => DB::transaction(function () use ($administration, $installed, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($installed, [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($changed, PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));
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
