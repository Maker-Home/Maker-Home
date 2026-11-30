<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\Hooks\BuildingHttp;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Http\Requests\IntegrationKeys\ReplaceIntegrationKeyRequest;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Hardware\HardwareKeySend;
use App\Services\Hooks\CheckedBuildingHttp;
use App\Support\Hooks\OutboundAnswer;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\PlainHttpSetting;
use Tests\Support\Hooks\FakeBuildingHttp;
use Tests\Support\TableText;

/**
 * The send of a key to a piece of hardware whose type says its key is sent (docs/design.md HW-4, SEC-65,
 * SEC-68): `sendTo` on making a key tied to it and on replacing that key. The key is made first and kept,
 * then sent by the checked call into the building, which the test fakes, to the fixed port and path, with
 * the address legacy hardware calls and the piece's settings; the answer says whether the piece took it.
 * What could never be taken is refused before a key is made. The sender's own guards are its own test's.
 */
final class HardwareKeySendTest extends HardwareTestCase
{
    /** The server's address for legacy hardware in these tests. */
    private const string SERVER = 'http://192.0.2.1:8193';

    /** The piece's address on the building's network. */
    private const string PIECE = '192.0.2.1';

    private FakeBuildingHttp $building;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->building = new FakeBuildingHttp;
        if ($this->name() !== 'test_an_address_outside_the_buildings_network_is_refused_by_the_real_check') {
            $this->app->when(HardwareKeySend::class)->needs(BuildingHttp::class)->give(fn (): FakeBuildingHttp => $this->building);
        }
        BuildingNetwork::allowLoopback($this->address, '192.0.2.1/16');
        PlainHttpSetting::serverAddress(self::SERVER);
    }

    public function test_a_key_is_made_sent_with_the_settings_and_each_answer_of_the_piece_is_said(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);

        $made = $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(201)->assertJsonPath('send', ['taken' => true, 'reason' => null, 'message' => null]);
        $key = (string) $made->json('key');
        $this->assertCount(1, $this->building->calls);
        $call = $this->building->calls[0];
        $this->assertSame('http://192.0.2.1:8437/setUp', $call['address']);
        $this->assertSame(CheckedBuildingHttp::SET_UP_SECONDS, $call['seconds']);
        $this->assertSame(['key' => $key, 'server' => self::SERVER, 'settings' => ['lockPin' => null, 'lockOnLevel' => 'high', 'greenLedPin' => null, 'greenLedOnLevel' => 'low', 'redLedPin' => null, 'redLedOnLevel' => 'low', 'exitButtonPin' => null, 'openSeconds' => 5, 'cardSystemUrl' => null, 'cardSystemDoorId' => null, 'cardSystemUntil' => null]], json_decode($call['body'], true));

        $keyId = (string) $made->json('integrationKey.id');
        $answers = [
            [new OutboundAnswer(403), 'pastFirstHour', 'The reader is past its first hour. Switch it off and on, then send again.'],
            [new OutboundAnswer(422), 'keyNotChecked', 'The reader could not check the key with this server. Check the server\'s address for legacy hardware.'],
            [new OutboundAnswer(null, 'noAnswer'), 'noAnswer', 'No reader answered at that address. Check the address and that it is switched on.'],
            [new OutboundAnswer(500), 'refused', 'The reader did not take the key. Switch it off and on, then send again.'],
        ];
        foreach ($answers as [$answer, $reason, $message]) {
            $this->building->answer($answer);
            $replaced = $this->replace($admin['headers'], $keyId, ['sendTo' => self::PIECE])->assertStatus(201)->assertJsonPath('send', ['taken' => false, 'reason' => $reason, 'message' => $message]);
            $key = (string) $replaced->json('key');
            $this->current($key)->assertStatus(200);
        }
        $this->assertCount(5, $this->building->calls);

        $trail = (string) json_encode(DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $keyId)->where('action', 'updated')->get(), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('http://192.0.2.1:8437/setUp', $trail, 'Each send is recorded on the key, with where it went.');
        $this->assertStringContainsString('pastFirstHour', $trail, 'And why it was not taken.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs', 'hook_outbox', 'idempotency_keys'], substr($key, (int) strrpos($key, '_') + 1)), 'The key\'s text is in no table.');
    }

    public function test_a_send_that_could_never_be_taken_is_refused_before_a_key_is_made(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);
        $reader = $this->addReader($admin['headers']);
        $keys = (new IntegrationKey)->newQuery()->count();

        $this->setUpWithKey($admin['headers'], $reader['id'], HardwareType::Reader, ['sendTo' => self::PIECE])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'This hardware takes its key from the page, so it is not sent.');
        $readerKey = (string) $this->setUpWithKey($admin['headers'], $reader['id'], HardwareType::Reader)->assertStatus(201)->json('integrationKey.id');
        $this->replace($admin['headers'], $readerKey, ['sendTo' => self::PIECE])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'This hardware takes its key from the page, so it is not sent.');
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Loose key', 'permissions' => ['access.access.check'], 'sendTo' => self::PIECE], $admin['headers'])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'A key tied to no hardware is not sent.');
        $keys = (new IntegrationKey)->newQuery()->count();
        $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => '192.0.2.1'])->assertStatus(201);

        PlainHttpSetting::serverAddress('');
        $other = $this->addLegacyReader($admin['headers']);
        $this->setUpWithKey($admin['headers'], $other, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'Set the server\'s address for legacy hardware in Settings first.');
        PlainHttpSetting::serverAddress(self::SERVER);
        PlainHttpSetting::set(false);
        $this->setUpWithKey($admin['headers'], $other, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'Turn on plain HTTP for legacy hardware in Settings first.');

        $this->assertSame($keys + 1, (new IntegrationKey)->newQuery()->count(), 'Only the send the fake took made a key.');

        // Sending on a replace asks what making the piece's key asks: the permission to manage that piece.
        $pieceKey = (string) (new IntegrationKey)->newQuery()->whereNull('revoked_at')->whereIn('hardware_id', (new Hardware)->newQuery()->where('public_id', $pieceId)->select('id'))->sole()->public_id;
        $keysAlone = $this->admin([...self::everyPermissionOf([Area::System]), Permission::AccessAccessCheck]);
        $this->replace($keysAlone['headers'], $pieceKey, ['sendTo' => self::PIECE])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertCount(1, $this->building->calls);
    }

    public function test_an_address_outside_the_buildings_network_is_refused_by_the_real_check(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);
        $keys = (new IntegrationKey)->newQuery()->count();

        $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => '192.0.2.1'])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'The server can\'t call this address. Enter the address of the reader on the building\'s network.');
        $this->assertSame($keys, (new IntegrationKey)->newQuery()->count(), 'No key is made.');
    }

    /**
     * Replace a key through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $keyId  The key's id.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    private function replace(array $as, string $keyId, array $body): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/integrationKeys/'.$keyId.'/replace', $body, $as);
        $this->app->forgetInstance(ReplaceIntegrationKeyRequest::class);
        $this->app->forgetInstance(MakeIntegrationKeyRequest::class);

        return $response;
    }
}
