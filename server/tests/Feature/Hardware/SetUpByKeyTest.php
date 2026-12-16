<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\IntegrationKeys\MadeIntegrationKey;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\MigrationWindow;
use App\Support\Permissions\GrantLimit;
use App\Support\SecondFactorPages\QrCodeSvg;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\TestCertificates;
use Tests\Support\TableText;

/**
 * A device is set up by making an integration key tied to it (docs/design.md HW-3, HW-4, API-22, PRM-12):
 * `makeIntegrationKey` with `hardwareId` makes a key tied to the piece, holding what was sent, with its pace,
 * end and networks as sent and nothing filled in, announced as a general key. It asks
 * `access.hardware.manage` for that piece, so a steward sets up hardware in their own area, and a piece
 * outside it is answered as one not on record; a piece not on record or retired is an unknown reference; a piece that holds a working key is
 * refused, and takes a key once that key is revoked or past its end. The key is answered once as text and
 * as a QR code of the key, a space and the server's address, and, where the server's certificate is
 * self-signed, a space and its fingerprint, which the answer carries too, for a key made and for one replaced alike,
 * and is never kept. The key's answer names its hardware, revoked or not, and the hardware's names its key.
 */
final class SetUpByKeyTest extends HardwareTestCase
{
    public function test_a_key_made_with_a_hardware_id_is_tied_to_it_and_holds_what_was_sent_with_nothing_filled_in(): void
    {
        $admin = $this->keeper();
        $added = $this->addReader($admin['headers'], 'Front door');

        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Front door key', 'permissions' => ['access.access.check', 'access.toolSession.end', 'system.job.view', 'system.scheduledJob.view'], 'heartbeatIntervalSeconds' => 120, 'hardwareId' => $added['id']], $admin['headers'])
            ->assertStatus(201)->assertHeader('Cache-Control', 'no-store');

        $made->assertJsonPath('integrationKey.hardware', ['id' => $added['id'], 'name' => 'Front door', 'type' => 'reader'])
            ->assertJsonPath('integrationKey.type', 'general')->assertJsonPath('integrationKey.permissions', ['access.access.check', 'access.toolSession.end', 'system.job.view', 'system.scheduledJob.view'])
            ->assertJsonPath('integrationKey.grantedPermissions', ['access.access.check', 'access.toolSession.end', 'system.job.view', 'system.scheduledJob.view'])
            ->assertJsonPath('integrationKey.heartbeatIntervalSeconds', 120)->assertJsonPath('integrationKey.allowedNetworks', null)
            ->assertJsonPath('integrationKey.madeBy.id', $admin['personId']);
        $piece = $this->stored(Hardware::class)->where('public_id', $added['id'])->sole();
        $key = $this->stored(IntegrationKey::class)->where('public_id', (string) $made->json('integrationKey.id'))->sole();
        $this->assertSame([$piece->id, null, $admin['personId']], [$key->hardware_id, $key->allowed_networks, $key->made_by_person], 'No network is forced on it.');
        $created = $this->announced(HookName::IntegrationKeyCreated);
        $this->assertSame('general', end($created)['type'] ?? null);
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'online');
        $this->assertSame(['id' => $key->public_id, 'publicId' => $key->short_code, 'name' => 'Front door key', 'allowedNetworks' => null], ApiTestCase::withoutTags($read->json('key')));
        $this->current((string) $made->json('key'))->assertStatus(200)->assertJsonPath('hardware.id', $added['id'])->assertJsonPath('heartbeatIntervalSeconds', 120);
        $this->assertFalse(TableText::anyHolds(['hardware', 'integration_keys', 'audit_entries', 'audit_sensitive_values', 'jobs'], substr((string) $made->json('key'), -32)), 'No table holds the key\'s secret.');
    }

    public function test_the_key_is_answered_once_as_text_and_as_a_qr_code_with_the_servers_address_made_and_replaced(): void
    {
        $admin = $this->keeper();
        $added = $this->addReader($admin['headers']);
        $url = rtrim((string) config('app.url'), '/');

        $made = $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201);
        $replaced = $this->callOperation('POST', '/api/v1/integrationKeys/'.$made->json('integrationKey.id').'/replace', headers: $admin['headers'])->assertStatus(201);
        $general = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => ['system.job.view', 'system.scheduledJob.view']], $admin['headers'])->assertStatus(201);

        foreach (['made' => $made, 'replaced' => $replaced, 'a general key' => $general] as $case => $response) {
            $key = (string) $response->json('key');
            $this->assertSame($url, $response->json('serverUrl'), $case);
            $this->assertStringEndsNotWith('/', (string) $response->json('serverUrl'));
            $this->assertNull($response->json('serverCertificateFingerprint'), "{$case}: no certificate is set in a test run.");
            $this->assertSame(QrCodeSvg::of($key.' '.$url, MadeIntegrationKey::QR_LABEL)->markup, $response->json('qrCode'), "{$case}: the code holds exactly the key, a space and the address.");
            $this->assertStringStartsWith('<svg ', (string) $response->json('qrCode'));
            $this->assertStringNotContainsString($key, (string) $response->json('qrCode'), 'The image draws the key and does not spell it.');
            $this->assertFalse(TableText::anyHolds(['integration_keys', 'audit_entries', 'audit_sensitive_values', 'jobs', 'idempotency_keys'], substr($key, -32)), "{$case}: nothing keeps the key.");
        }
    }

    public function test_a_self_signed_server_certificate_puts_its_fingerprint_in_the_answer_and_the_qr_code_after_the_address(): void
    {
        $admin = $this->keeper();
        $added = $this->addReader($admin['headers']);
        $url = rtrim((string) config('app.url'), '/');
        $certificate = TestCertificates::selfSigned();
        config(['app.server_certificate' => $certificate['file']]);

        $made = $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201)->assertJsonPath('serverCertificateFingerprint', $certificate['fingerprint']);
        $key = (string) $made->json('key');
        $this->assertSame(QrCodeSvg::of($key.' '.$url.' '.$certificate['fingerprint'], MadeIntegrationKey::QR_LABEL)->markup, $made->json('qrCode'), 'The code holds the key, the address and the fingerprint, each after one space.');

        config(['app.server_certificate' => TestCertificates::fromAnAuthority()]);
        $this->callOperation('POST', '/api/v1/integrationKeys/'.$made->json('integrationKey.id').'/replace', headers: $admin['headers'])->assertStatus(201)->assertJsonPath('serverCertificateFingerprint', null);
    }

    public function test_it_asks_to_manage_that_piece_so_a_steward_sets_up_hardware_in_their_area_alone(): void
    {
        $keeper = $this->keeper();
        $own = $this->area($keeper['headers']);
        $other = $this->area($keeper['headers']);
        $inside = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$this->ids->next()->value, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $own]], $keeper['headers'])->assertStatus(201)->json('id');
        $outside = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$this->ids->next()->value, 'type' => 'reader', 'location' => ['type' => 'area', 'id' => $other]], $keeper['headers'])->assertStatus(201)->json('id');
        $steward = $this->steward($own);
        $keysAlone = $this->admin([...self::everyPermissionOf([Area::System]), Permission::AccessHardwareView]);
        $body = ['permissions' => ['system.job.view', 'system.scheduledJob.view']];

        $outOfReach = $this->setUpWithKey($steward, $outside, HardwareType::Reader, $body)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $nothing = $this->setUpWithKey($steward, $this->ids->next()->value, HardwareType::Reader, $body)->assertStatus(422);
        $this->assertSame($nothing->json('error'), $outOfReach->json('error'), 'Hardware out of reach is answered as hardware not on record.');
        $this->assertSame($nothing->json('error'), $this->setUpWithKey($keysAlone['headers'], $inside, HardwareType::Reader, $body)->assertStatus(422)->json('error'), 'So is hardware the maker may see and not manage.');
        $this->assertSame(0, $this->keysOf($outside) + $this->keysOf($inside), 'Nothing is made.');

        $this->setUpWithKey($steward, $inside, HardwareType::Reader, $body)->assertStatus(201)->assertJsonPath('integrationKey.hardware.id', $inside);
    }

    public function test_hardware_not_on_record_or_retired_is_an_unknown_reference(): void
    {
        $admin = $this->keeper();
        $retired = $this->addReader($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);

        foreach (['not on record' => $this->ids->next()->value, 'retired' => $retired['id']] as $case => $id) {
            $this->setUpWithKey($admin['headers'], $id)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.hardwareId', 'Nothing with this id could be found.');
        }
        $this->assertSame(0, $this->keysOf($retired['id']));
        $this->setUpWithKey($admin['headers'], 'not-an-id')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_an_id_followed_by_a_newline_is_an_invalid_argument(): void
    {
        $admin = $this->keeper();
        $added = $this->addReader($admin['headers']);

        $this->setUpWithKey($admin['headers'], $added['id']."\n")->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(0, $this->keysOf($added['id']));
    }

    public function test_a_piece_with_a_working_key_is_refused_another_and_takes_one_once_that_key_is_revoked_or_past_its_end(): void
    {
        $admin = $this->keeper();
        $added = $this->addReader($admin['headers']);
        $first = (string) $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201)->json('integrationKey.id');

        $online = $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(409);
        $this->travel(131)->seconds();
        $this->callOperation('GET', '/api/v1/hardware/'.$added['id'], headers: $admin['headers'])->assertJsonPath('state', 'offline');
        $offline = $this->setUpWithKey($admin['headers'], $added['id']);
        foreach ([$online, $offline] as $refused) {
            $refused->assertJsonPath('error.code', 'takenByAnother')->assertJsonPath('error.message', 'This hardware already has a working key. Replace or revoke that key first.');
        }
        $this->assertSame(1, $this->keysOf($added['id']), 'Nothing is made.');

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$first, headers: $admin['headers'])->assertStatus(200);
        $second = (string) $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201)->json('integrationKey.id');
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$first, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'revoked')->assertJsonPath('hardware.id', $added['id']);

        // The second key ends, as no operation makes it end at once.
        $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('integration_keys')->where('public_id', $second)->update(['expires_at' => CarbonImmutable::now()->subSecond()->utc()]));
        $this->setUpWithKey($admin['headers'], $added['id'])->assertStatus(201);
        $this->assertSame(3, $this->keysOf($added['id']));
    }

    /**
     * An admin who manages the hardware and the integration keys: the system and access areas at manage.
     *
     * @return array{personId: string, headers: array<string, string>}
     */
    private function keeper(): array
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));

        return ['personId' => $admin['personId'], 'headers' => $admin['headers']];
    }

    /**
     * An area of the test's own, at the top.
     *
     * @param  array<string, string>  $as  Who makes it.
     */
    private function area(array $as): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $as)->assertStatus(201)->json('id');
    }

    /**
     * A person signed in whose access at manage is limited to one area, and who manages the integration
     * keys everywhere: a steward who may make keys.
     *
     * @param  string  $areaId  The area's id.
     * @return array<string, string> Their headers.
     */
    private function steward(string $areaId): array
    {
        $steward = $this->admin(self::everyPermissionOf([Area::System]));
        $this->grantPermissions($steward['person'], self::everyPermissionOf([Area::Access]), new GrantLimit(HoldingLimitType::Area, $areaId));

        return $steward['headers'];
    }

    /**
     * How many keys were ever tied to a piece.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    private function keysOf(string $hardwareId): int
    {
        return $this->stored(IntegrationKey::class)->whereIn('hardware_id', $this->stored(Hardware::class)->where('public_id', $hardwareId)->select('id'))->count();
    }
}
