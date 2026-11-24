<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\WorkingTable;
use App\Models\Files\StoredFile;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\WorkingStore;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Services\HardwareReleases\HardwareReleaseKeys;
use App\Services\HardwareReleases\HardwareReleases;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Integrations\PluginSettingValues;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Files\StoredFileDamaged;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\SettingDeclarations;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\HardwareReleases\ReleaseFixture;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\Support\TableText;

/**
 * The operations of the releases hardware takes from the server, end to end (docs/design.md HW-15, INT-14,
 * SEC-59, PRM-5): uploading, listing and deleting a release, ordering a piece to run one, the order in the
 * piece's own state read, and the two reads a piece makes of it with its own key, the statement and the
 * program. Who may call each, as declared; a key's read of anything but its own piece's standing order is
 * not found, alike; a repeat of an upload keeps one release; nothing read by a piece is stored along the way;
 * and no program, signature or key is in a log line or the audit trail.
 *
 * Each test leaves no release and no release key behind, since the run's database is shared by the tests
 * after it, and makes its releases at versions of its own.
 */
final class HardwareReleaseOperationsTest extends HardwareTestCase
{
    use LocalStorageInTest;

    /** A moment still inside an order's 24 hours, in seconds from when it was made. */
    private const int INSIDE_SECONDS = 86_000;

    /** A moment past them. */
    private const int PAST_SECONDS = 86_500;

    protected StaticSettings $settings;

    private MemoryLogger $log;

    /** @var list<string> The versions this test made releases at. */
    private array $versions = [];

    /** @var list<string> The keys of the pieces that stated a version in this test. */
    private array $statingKeys = [];

    /** The storage plugin the test keeps its programs with. */
    private InstalledPlugin $storage;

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
        BuildingNetwork::allowLoopback($this->address);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        foreach ([StoredFiles::class, HardwareService::class, HardwareAnswers::class] as $reads) {
            $this->app->forgetInstance($reads);
        }
        $this->useLocalStorageRoot();
        $this->storage = $this->placeLocalStorage();
        $this->forgetKey();
        $this->app->make(HardwareReleaseKeys::class)->make(HardwareType::Reader);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // A piece that states a release's version keeps it on file: each states one no release of a test has.
        foreach ($this->statingKeys as $key) {
            $this->travel(11)->seconds();
            $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($key), 'User-Agent' => 'makerhome-reader/0']);
        }
        foreach ($this->stored(HardwareRelease::class)->where('hardware_type', 'reader')->whereIn('version', $this->versions === [] ? [''] : $this->versions)->get() as $release) {
            $this->app->make(HardwareReleases::class)->remove($release);
        }
        $this->forgetKey();
        parent::tearDown();
    }

    public function test_an_admin_who_manages_all_hardware_uploads_a_release_which_is_listed_and_written_to_the_audit_trail(): void
    {
        $admin = $this->manager();
        $version = $this->version();
        $program = $this->program();

        $uploaded = $this->upload($admin['headers'], $version, $program)->assertStatus(200);

        $id = (string) $uploaded->json('id');
        $this->assertSame(['reader', $version, strlen($program), hash('sha256', $program), $admin['personId'], false], [$uploaded->json('type'), $uploaded->json('version'), $uploaded->json('sizeBytes'), $uploaded->json('sha256'), $uploaded->json('uploadedBy.id'), $uploaded->json('inUse')]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'hardwareRelease')->where('record_public_id', $id)->where('action', 'created')->count());
        $listed = $this->callOperation('GET', '/api/v1/hardwareReleases?type=reader&limit=200', headers: $admin['headers'])->assertStatus(200);
        $this->assertContains($id, array_column((array) $listed->json('items'), 'id'));
        $marker = bin2hex(substr($program, -16));
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values'], $marker), 'No program is in the audit trail.');
        $this->assertNotLogged($program, 'the program');
    }

    public function test_the_same_upload_again_is_answered_with_the_release_on_file_and_another_program_at_that_version_is_refused(): void
    {
        $admin = $this->manager();
        $version = $this->version();
        $program = $this->program();
        $first = (string) $this->upload($admin['headers'], $version, $program)->assertStatus(200)->json('id');

        $again = $this->upload($admin['headers'], $version, $program)->assertStatus(200);
        $other = $this->upload($admin['headers'], $version.'.0', $this->program())->assertStatus(400);

        $this->assertSame($first, $again->json('id'));
        $this->assertSame('malformed', $other->json('error.code'));
        $this->assertArrayHasKey('releaseVersion', (array) $other->json('error.fields'));
        $this->assertSame(1, $this->stored(HardwareRelease::class)->where('hardware_type', 'reader')->where('version', 'like', $version.'%')->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'hardwareRelease')->where('record_public_id', $first)->count(), 'The repeat writes nothing.');
    }

    public function test_an_upload_is_refused_for_a_type_that_takes_none_a_version_not_numbered_and_a_file_that_is_no_program(): void
    {
        $admin = $this->manager();

        $this->upload($admin['headers'], $this->version(), $this->program(), 'wallDisplay')->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->upload($admin['headers'], '0.4.x', $this->program())->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->upload($admin['headers'], $this->version(), '%PDF-1.4 not a program')->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
    }

    public function test_uploading_deleting_and_ordering_ask_a_recent_reauthentication(): void
    {
        $admin = $this->manager();
        $release = $this->released($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $this->reauthentications->given = false;

        $this->upload($admin['headers'], $this->version(), $this->program())->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$release['id'], headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_id'));
    }

    public function test_a_viewer_lists_releases_and_may_upload_order_or_delete_none(): void
    {
        $admin = $this->manager();
        $release = $this->released($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $viewer = $this->admin([Area::Access->value => Level::View]);

        $listed = $this->callOperation('GET', '/api/v1/hardwareReleases?limit=200', headers: $viewer['headers'])->assertStatus(200);
        $this->assertContains($release['id'], array_column((array) $listed->json('items'), 'id'));
        $this->upload($viewer['headers'], $this->version(), $this->program())->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.manage');
        $this->order($viewer['headers'], $reader['id'], $release['id'], null)->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.manage');
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$release['id'], headers: $viewer['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.manage');
        $this->callOperation('GET', '/api/v1/hardwareReleases', headers: $this->admin([Area::Members->value => Level::Manage])['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.view');
    }

    public function test_an_area_steward_orders_a_piece_in_their_area_lists_releases_and_may_neither_upload_nor_delete_nor_order_outside_it(): void
    {
        $admin = $this->manager();
        $own = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $inside = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$this->ids->next()->value, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $own]], $admin['headers'])->assertStatus(201)->json('id');
        $outside = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$this->ids->next()->value, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $other]], $admin['headers'])->assertStatus(201)->json('id');
        $release = $this->released($admin['headers']);
        $steward = $this->steward($own);

        $listed = $this->callOperation('GET', '/api/v1/hardwareReleases?limit=200', headers: $steward)->assertStatus(200);
        $this->assertContains($release['id'], array_column((array) $listed->json('items'), 'id'), 'A steward lists every release.');
        $this->order($steward, $inside, $release['id'], null)->assertStatus(200)->assertJsonPath('release.version', $release['version']);
        $this->order($steward, $outside, $release['id'], null)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->upload($steward, $this->version(), $this->program())->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.manage');
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$release['id'], headers: $steward)->assertStatus(403)->assertJsonPath('error.permission', 'access.hardware.manage');

        $this->assertNull($this->stored(Hardware::class)->where('public_id', $outside)->value('release_id'));
    }

    public function test_an_integration_key_and_a_personal_token_given_the_permission_upload_and_order_and_the_key_is_recorded(): void
    {
        $admin = $this->admin([Area::Access->value => Level::Manage, Area::System->value => Level::Manage]);
        $key = $this->makeKey($admin['headers'], ['access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.create', 'access.hardwareRelease.delete']);
        $reader = $this->reader($admin['headers']);
        $token = $this->callers->withPersonalToken($admin['person']);

        $uploaded = $this->upload($this->withKey($key['key']), $this->version(), $this->program())->assertStatus(200);
        $this->order($this->withKey($key['key']), $reader['id'], (string) $uploaded->json('id'), null)->assertStatus(200);
        $byToken = $this->upload($token['headers'], $this->version(), $this->program())->assertStatus(200);

        $this->assertNull($uploaded->json('uploadedBy'));
        $rows = (array) $this->callOperation('GET', '/api/v1/hardwareReleases?type=reader&limit=200', headers: $admin['headers'])->json('items');
        $this->assertContains($key['id'], array_column($rows, 'uploadedByIntegrationKeyId'), 'A caller who may see keys is given the key that uploaded it.');
        $piece = $this->stored(Hardware::class)->where('public_id', $reader['id'])->sole();
        $this->assertNull($piece->release_ordered_by_person_id);
        $this->assertNotNull($piece->release_ordered_by_integration_key_id);
        $this->assertSame($admin['personId'], $byToken->json('uploadedBy.id'));
        $this->order($token['headers'], $reader['id'], (string) $byToken->json('id'), null)->assertStatus(200);
    }

    public function test_an_order_is_answered_with_the_piece_audited_with_who_and_back_from_and_the_piece_reads_it_in_its_state_read(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $version = '07.'.random_int(1, 999_999).'.0';
        $release = $this->released($admin['headers'], $version);
        $higher = '8.'.random_int(1, 999_999);
        $this->released($admin['headers'], $higher.'.0');
        $this->states($reader['key'], $higher);
        $before = $this->hardwareEntries($reader['id'], 'updated');

        $ordered = $this->order($admin['headers'], $reader['id'], $release['id'], $higher)->assertStatus(200);

        $this->assertSame($version, $ordered->json('release.version'), 'The version is given exactly as it was uploaded.');
        $this->assertNull($ordered->json('releaseNotTaken'));
        $piece = $this->stored(Hardware::class)->where('public_id', $reader['id'])->sole();
        $this->assertSame($higher, $piece->release_back_from);
        $this->assertSame($admin['person']->id, $piece->release_ordered_by_person_id);
        $this->assertSame($before + 1, $this->hardwareEntries($reader['id'], 'updated'));
        $entry = DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $reader['id'])->where('action', 'updated')->orderByDesc('id')->value('changes');
        $this->assertStringContainsString($higher, (string) $entry, 'The order is audited with the version it goes back from.');
        $this->current($reader['key'])->assertStatus(200)->assertJsonPath('hardware.release.version', $version);
    }

    public function test_an_order_moving_forward_records_no_back_from_and_a_version_moved_since_the_form_was_drawn_is_refused(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $this->states($reader['key'], '0.1.0');

        $this->order($admin['headers'], $reader['id'], $release['id'], '0.0.9')->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_id'));
        $this->order($admin['headers'], $reader['id'], $release['id'], '0.1.0')->assertStatus(200);

        $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_back_from'));
    }

    public function test_an_order_names_a_release_of_the_pieces_own_type_and_a_retired_piece_is_not_found(): void
    {
        $admin = $this->manager();
        $release = $this->released($admin['headers']);
        $display = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Display '.$this->ids->next()->value, 'type' => 'wallDisplay'], $admin['headers'])->assertStatus(201)->json('id');
        $retired = $this->addReader($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);

        $this->order($admin['headers'], $display, $release['id'], null)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->order($admin['headers'], $this->addReader($admin['headers'])['id'], 'A1b2C3d4E5f6G7h8I9j0Kl', null)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->order($admin['headers'], $retired['id'], $release['id'], null)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_an_order_ends_when_the_piece_states_its_version_and_one_not_taken_in_24_hours_is_shown_until_the_next(): void
    {
        $admin = $this->manager();
        $taken = $this->reader($admin['headers']);
        $notTaken = $this->reader($admin['headers']);
        $version = '0.'.random_int(1, 999_999).'.0';
        $release = $this->released($admin['headers'], $version);
        $this->order($admin['headers'], $taken['id'], $release['id'], null)->assertStatus(200);
        $this->order($admin['headers'], $notTaken['id'], $release['id'], null)->assertStatus(200);

        $this->states($taken['key'], substr($version, 0, -2));
        $this->current($taken['key'])->assertJsonPath('hardware.release', null)->assertJsonPath('hardware.releaseNotTaken', null);
        $listed = $this->callOperation('GET', '/api/v1/hardwareReleases?type=reader&limit=200', headers: $admin['headers'])->assertStatus(200);
        $row = array_values(array_filter((array) $listed->json('items'), static fn (mixed $item): bool => is_array($item) && $item['id'] === $release['id']))[0] ?? null;
        $this->assertIsArray($row);
        $this->assertTrue($row['inUse'], 'A piece states 0.x for 0.x.0.');
        $this->travel(self::INSIDE_SECONDS)->seconds();
        $this->current($notTaken['key'])->assertJsonPath('hardware.release.version', $version);
        $this->travel(self::PAST_SECONDS - self::INSIDE_SECONDS)->seconds();
        $this->current($notTaken['key'])->assertJsonPath('hardware.release', null)->assertJsonPath('hardware.releaseNotTaken.version', $version);
    }

    public function test_the_last_fault_of_the_update_reported_while_the_order_stood_is_kept_with_it_and_shown_once_it_ends_not_taken(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);
        $first = ['code' => 'updateFailed', 'part' => 'update', 'text' => 'The update to '.$release['version'].' is refused: its signature does not match'];
        $last = ['code' => 'updateWentBack', 'part' => 'update', 'text' => 'The update to '.$release['version'].' did not reach the server in its time, so 0.1.0 was put back'];

        $this->report($reader['key'], [$first])->assertStatus(204);
        $this->report($reader['key'], [$last])->assertStatus(204);
        $this->travel(self::PAST_SECONDS)->seconds();
        $this->report($reader['key'], [])->assertStatus(204);

        $this->current($reader['key'])->assertJsonPath('hardware.faults', [])->assertJsonPath('hardware.releaseNotTaken.version', $release['version'])->assertJsonPath('hardware.releaseNotTaken.fault', $last['text']);
        $this->order($this->manager()['headers'], $reader['id'], $release['id'], null)->assertStatus(200)->assertJsonPath('releaseNotTaken', null);
        $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_fault'), 'The next order keeps no fault of the last.');
    }

    public function test_deleting_a_release_ends_every_order_that_names_it(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);

        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$release['id'], headers: $admin['headers'])->assertStatus(204);

        $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_id'));
        $this->current($reader['key'])->assertJsonPath('hardware.release', null);
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$release['id'], headers: $admin['headers'])->assertStatus(404);
    }

    public function test_the_ordered_piece_reads_its_signed_statement_never_stored_and_with_no_signature_in_a_log_line(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $program = $this->program();
        $release = $this->released($admin['headers'], null, $program);
        $higher = '9.'.random_int(1, 999_999);
        $this->released($admin['headers'], $higher);
        $this->states($reader['key'], $higher);
        $this->order($admin['headers'], $reader['id'], $release['id'], $higher)->assertStatus(200);

        $read = $this->statement($reader['key'], $release['version'])->assertStatus(200);

        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertStringStartsWith('text/plain', (string) $read->headers->get('Content-Type'));
        $text = (string) $read->getContent();
        $expected = "makerhome-reader release\nversion {$release['version']}\nsize ".strlen($program)."\nsha256 ".hash('sha256', $program)."\nbackFrom {$higher}\n";
        $this->assertStringStartsWith($expected.'signature ', $text);
        $signature = base64_decode(substr($text, strlen($expected) + strlen('signature '), -1), true);
        if ($signature === false || $signature === '') {
            $this->fail('The signature is standard base64.');
        }
        $this->assertTrue(sodium_crypto_sign_verify_detached($signature, $expected, $this->publicKey()), 'The type\'s key signed every byte before the signature.');
        $this->assertNotLogged($signature, 'the signature');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs'], base64_encode($signature)));
    }

    public function test_the_program_is_read_whole_or_from_a_byte_inside_it_and_never_stored(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $program = $this->program();
        $release = $this->released($admin['headers'], null, $program);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);
        $size = strlen($program);

        $whole = $this->programRead($reader['key'], $release['version'])->assertStatus(200);
        $rest = $this->programRead($reader['key'], $release['version'], ['Range' => 'bytes=10-'])->assertStatus(206);
        $past = $this->programRead($reader['key'], $release['version'], ['Range' => 'bytes='.$size.'-'])->assertStatus(200);
        $other = $this->programRead($reader['key'], $release['version'], ['Range' => 'bytes=0-9'])->assertStatus(200);

        $this->assertSame($program, $whole->streamedContent());
        $this->assertSame('application/octet-stream', $whole->headers->get('Content-Type'));
        $this->assertSame('no-store', $whole->headers->get('Cache-Control'));
        $this->assertSame(substr($program, 10), $rest->streamedContent());
        $this->assertSame('bytes 10-'.($size - 1).'/'.$size, $rest->headers->get('Content-Range'));
        $this->assertSame((string) ($size - 10), $rest->headers->get('Content-Length'));
        $this->assertSame('no-store', $rest->headers->get('Cache-Control'));
        $this->assertSame($program, $past->streamedContent());
        $this->assertSame($program, $other->streamedContent());
        $this->assertNotLogged($program, 'the program');
    }

    public function test_a_key_reads_only_its_own_pieces_standing_order_and_everything_else_is_not_found_alike(): void
    {
        $admin = $this->admin([Area::Access->value => Level::Manage, Area::System->value => Level::Manage]);
        $ordered = $this->reader($admin['headers']);
        $another = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $later = $this->released($admin['headers']);
        $this->order($admin['headers'], $ordered['id'], $release['id'], null)->assertStatus(200);
        $notFound = $this->statement($another['key'], '0.0.1')->assertStatus(404)->json();

        $this->statement($ordered['key'], $release['version'])->assertStatus(200);
        foreach ([
            'another piece\'s release' => $this->statement($another['key'], $release['version']),
            'another piece\'s program' => $this->programRead($another['key'], $release['version']),
            'a release on file not ordered' => $this->statement($ordered['key'], $later['version']),
            'the same version written otherwise' => $this->statement($ordered['key'], $release['version'].'.0'),
            'a frontend\'s key' => $this->statement($this->makeKey($admin['headers'], ['access.hardware.view', 'access.hardwareRelease.view'])['key'], $release['version']),
        ] as $case => $answer) {
            $this->assertSame(404, $answer->getStatusCode(), $case);
            $this->assertSame($notFound, $answer->json(), $case.' is answered as a version never ordered is.');
        }
        $this->callOperation('GET', '/api/v1/hardware/current/releases/'.$release['version'].'/statement', headers: $admin['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->travel(self::PAST_SECONDS)->seconds();
        $this->assertSame($notFound, $this->statement($ordered['key'], $release['version'])->assertStatus(404)->json(), 'An order that ended is not found.');
        $this->assertSame($notFound, $this->programRead($ordered['key'], $release['version'])->assertStatus(404)->json());
    }

    public function test_a_deleted_release_is_not_found_to_the_piece_that_was_ordered_to_run_it(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$release['id'], headers: $admin['headers'])->assertStatus(204);

        $this->statement($reader['key'], $release['version'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->programRead($reader['key'], $release['version'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_release_a_reader_states_it_runs_is_not_deleted_until_that_reader_is_retired_and_one_no_reader_states_is(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $running = $this->released($admin['headers']);
        $unused = $this->released($admin['headers']);
        $this->states($reader['key'], $running['version'].'.0');

        $refused = $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$running['id'], headers: $admin['headers'])->assertStatus(422);

        $this->assertSame('stillInUse', $refused->json('error.code'));
        $this->assertSame("You can't delete a release a reader is running. Update that reader to another release first.", $refused->json('error.message'));
        $this->assertTrue($this->stored(HardwareRelease::class)->where('public_id', $running['id'])->exists(), 'A version a reader states keeps its one program.');
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$unused['id'], headers: $admin['headers'])->assertStatus(204);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/hardwareReleases/'.$running['id'], headers: $admin['headers'])->assertStatus(204);
    }

    public function test_the_list_passes_over_a_release_whose_program_is_gone(): void
    {
        $admin = $this->manager();
        $gone = $this->released($admin['headers']);
        $kept = $this->released($admin['headers']);
        $release = $this->stored(HardwareRelease::class)->where('public_id', $gone['id'])->sole();
        DB::transaction(fn (): int => $this->app->make(StoredFiles::class)->removeAllOf(HardwareReleases::PURPOSE, $release));

        $listed = $this->callOperation('GET', '/api/v1/hardwareReleases?type=reader&limit=200', headers: $admin['headers'])->assertStatus(200);

        $ids = array_column((array) $listed->json('items'), 'id');
        $this->assertContains($kept['id'], $ids);
        $this->assertNotContains($gone['id'], $ids);
    }

    public function test_an_order_from_a_version_no_release_on_file_has_goes_back_from_none(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $higher = '8.'.random_int(1, 999_999).'.1';
        $this->states($reader['key'], $higher);

        $this->order($admin['headers'], $reader['id'], $release['id'], $higher)->assertStatus(200)->assertJsonPath('release.version', $release['version']);

        $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_back_from'));
        $this->assertStringNotContainsString('backFrom', (string) $this->statement($reader['key'], $release['version'])->assertStatus(200)->getContent());
    }

    public function test_a_retired_or_a_revoked_pieces_key_is_refused_as_no_key_on_either_read(): void
    {
        $admin = $this->manager();
        $retired = $this->reader($admin['headers']);
        $revoked = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        foreach ([$retired, $revoked] as $piece) {
            $this->order($admin['headers'], $piece['id'], $release['id'], null)->assertStatus(200);
            $this->statement($piece['key'], $release['version'])->assertStatus(200);
        }

        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);
        $hardwareId = $this->stored(Hardware::class)->where('public_id', $revoked['id'])->value('id');
        $this->app->make(IntegrationKeyService::class)->revoke((new IntegrationKey)->newQuery()->where('hardware_id', $hardwareId)->whereNull('revoked_at')->sole());

        foreach (['retired' => $retired['key'], 'revoked' => $revoked['key']] as $case => $key) {
            $this->assertSame('noCredential', $this->statement($key, $release['version'])->assertStatus(401)->json('error.code'), $case);
            $this->assertSame('noCredential', $this->programRead($key, $release['version'])->assertStatus(401)->json('error.code'), $case);
        }
    }

    public function test_once_the_piece_states_the_ordered_version_neither_read_finds_it(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);
        $this->statement($reader['key'], $release['version'])->assertStatus(200);

        $this->states($reader['key'], $release['version']);

        $this->statement($reader['key'], $release['version'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->programRead($reader['key'], $release['version'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_statement_is_unavailable_where_the_type_has_no_release_key(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $release = $this->released($admin['headers']);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);
        $this->forgetKey();

        $this->statement($reader['key'], $release['version'])->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
    }

    public function test_a_damaged_program_is_never_given_whole(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $program = $this->program();
        $release = $this->released($admin['headers'], null, $program);
        $this->order($admin['headers'], $reader['id'], $release['id'], null)->assertStatus(200);
        $owner = (int) $this->stored(HardwareRelease::class)->where('public_id', $release['id'])->value('id');
        $location = (string) $this->stored(StoredFile::class)->where('purpose', HardwareReleases::PURPOSE)->where('owner_id', $owner)->value('location');
        $folder = (string) $this->app->make(PluginSettingValues::class)->settingsOf($this->storage)->text(LocalDiskStorage::FOLDER_SETTING);
        // Damage no code makes: one byte of the kept program changed, as a failing disk would leave it.
        file_put_contents($folder.'/'.$location, substr($program, 0, -1).chr(ord($program[-1]) ^ 0xFF));

        // Read past the test case's own check of an answer, which would read the body whole first.
        $read = $this->call('GET', '/api/v1/hardware/current/releases/'.$release['version'].'/program', server: $this->transformHeadersToServerVars($this->withKey($reader['key'])));
        $this->assertSame(200, $read->getStatusCode());
        $damaged = false;
        $level = ob_get_level();
        ob_start();
        try {
            $read->baseResponse->sendContent();
        } catch (StoredFileDamaged) {
            $damaged = true;
        } finally {
            $given = '';
            while (ob_get_level() > $level) {
                $given = (string) ob_get_clean().$given;
            }
        }

        $this->assertTrue($damaged, 'The read stops where the program is found damaged.');
        $this->assertLessThan(strlen($program), strlen($given), 'Its last part is never given.');
    }

    /**
     * Upload a release.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $version  Its version, kept for removal after the test.
     * @param  string  $program  The program's bytes.
     * @param  string  $type  The type's key.
     * @return TestResponse<Response>
     */
    private function upload(array $as, string $version, string $program, string $type = 'reader'): TestResponse
    {
        $this->versions[] = $version;

        return $this->callOperationWithBody('PUT', '/api/v1/hardwareTypes/'.$type.'/releases/'.$version, $program, 'application/octet-stream', $as);
    }

    /**
     * A reader's release uploaded through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $version  Its version; one of the test's own where none is given.
     * @param  ?string  $program  Its program; one of its own where none is given.
     * @return array{id: string, version: string}
     */
    private function released(array $as, ?string $version = null, ?string $program = null): array
    {
        $version ??= $this->version();
        $id = (string) $this->upload($as, $version, $program ?? $this->program())->assertStatus(200)->json('id');

        return ['id' => $id, 'version' => $version];
    }

    /**
     * Order a piece to run a release, as a client that read the piece first.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $hardwareId  The piece's id.
     * @param  string  $releaseId  The release's id.
     * @param  ?string  $shown  The version the form showed.
     * @return TestResponse<Response>
     */
    private function order(array $as, string $hardwareId, string $releaseId, ?string $shown): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/hardware/'.$hardwareId.'/installRelease', ['releaseId' => $releaseId, 'softwareVersion' => $shown], $as);
    }

    /**
     * A piece states a version, on a call of its own key later than the last stamp.
     *
     * @param  string  $key  The piece's key.
     * @param  string  $version  The version it states.
     */
    private function states(string $key, string $version): void
    {
        $this->statingKeys[] = $key;
        $this->travel(11)->seconds();
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($key), 'User-Agent' => 'makerhome-reader/'.$version])->assertStatus(200);
    }

    /**
     * A piece reports its health with its key, as the reference reader sends it.
     *
     * @param  string  $key  The piece's key.
     * @param  list<array{code: string, part: string, text: string}>  $faults  Its faults.
     * @return TestResponse<Response>
     */
    private function report(string $key, array $faults): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '0.1.0', 'faults' => $faults], $this->withKey($key));
    }

    /**
     * The statement read with a key.
     *
     * @param  string  $key  The key's text.
     * @param  string  $version  The version the path names.
     * @return TestResponse<Response>
     */
    private function statement(string $key, string $version): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/hardware/current/releases/'.$version.'/statement', headers: $this->withKey($key));
    }

    /**
     * The program read with a key.
     *
     * @param  string  $key  The key's text.
     * @param  string  $version  The version the path names.
     * @param  array<string, string>  $headers  More headers, such as `Range`.
     * @return TestResponse<Response>
     */
    private function programRead(string $key, string $version, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/hardware/current/releases/'.$version.'/program', headers: [...$this->withKey($key), ...$headers]);
    }

    /**
     * That no line of the log holds some bytes, in any form a log line would hold them: as they are, as
     * standard base64 and as hex, each of the whole.
     *
     * @param  string  $bytes  The bytes, such as a program or a signature.
     * @param  string  $what  What they are, for the failure.
     */
    private function assertNotLogged(string $bytes, string $what): void
    {
        $logged = print_r($this->log->entries(), true);
        $tail = substr($bytes, -24);
        $this->assertStringNotContainsString($tail, $logged, "No line of the log holds {$what} as it is.");
        $this->assertStringNotContainsString(substr(base64_encode($bytes), -36, 32), $logged, "No line of the log holds {$what} in base64.");
        $this->assertStringNotContainsString(bin2hex($tail), $logged, "No line of the log holds {$what} in hex.");
    }

    /**
     * A version of the test's own, which no other test makes.
     */
    private function version(): string
    {
        return '5.'.random_int(1, 999_999_999).'.'.random_int(1, 999);
    }

    /**
     * A program of the test's own: the fixture's, with bytes of its own after it.
     */
    private function program(): string
    {
        return ReleaseFixture::program().random_bytes(64);
    }

    /**
     * The reader's public key, its 32 raw bytes.
     *
     * @return non-empty-string
     */
    private function publicKey(): string
    {
        $block = (string) $this->app->make(HardwareReleaseKeys::class)->publicKey(HardwareType::Reader);
        $raw = base64_decode(implode('', array_slice(explode("\n", trim($block)), 1, -1)), true);
        if ($raw === false || $raw === '') {
            $this->fail('The public key is standard base64.');
        }
        $this->assertSame(32, strlen($raw));

        return $raw;
    }

    /**
     * Remove the reader's release key, so the test starts and ends with none of another's.
     */
    private function forgetKey(): void
    {
        $this->app->make(WorkingStore::class)->write(WorkingTable::HardwareReleaseKeys, static fn (Builder $table): int => $table->where('hardware_type', 'reader')->delete());
    }

    /**
     * An area at the top, made through the operation.
     *
     * @param  array<string, string>  $as  The headers of who makes it.
     * @return string Its id.
     */
    private function area(array $as): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $as)->assertStatus(201)->json('id');
    }

    /**
     * A person signed in whose role, access at manage and nothing else, is limited to one area.
     *
     * @param  string  $areaId  The area's id.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId): array
    {
        $signedIn = $this->callers->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));

        return $signedIn['headers'];
    }
}
