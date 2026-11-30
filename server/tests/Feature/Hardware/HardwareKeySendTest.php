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
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Hooks\OutboundAnswer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\PlainHttpSetting;
use Tests\Support\Hooks\FakeBuildingHttp;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The send of a key to a piece of hardware whose type says its key is sent (docs/design.md HW-4, SEC-65,
 * SEC-68): `sendTo` on making a key tied to it and on replacing that key. The key is made first and kept,
 * then sent by the checked call into the building, which the test fakes, to the fixed port and path, with
 * the address legacy hardware calls and the piece's settings; the answer says whether the piece took it.
 * What could never be taken is refused before anything is called, and the piece is then asked whether it
 * will take a key before one is made. The sender's own guards are its own test's.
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
        $this->assertCount(2, $this->building->calls);
        $this->assertSame(['GET', 'http://192.0.2.1:8437/setUp', CheckedBuildingHttp::PROBE_SECONDS], [$this->building->calls[0]['method'], $this->building->calls[0]['address'], $this->building->calls[0]['seconds']], 'The piece is asked first.');
        $call = $this->building->calls[1];
        $this->assertSame(['POST', 'http://192.0.2.1:8437/setUp'], [$call['method'], $call['address']]);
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
            $this->building->answer(new OutboundAnswer(204), $answer);
            $replaced = $this->replace($admin['headers'], $keyId, ['sendTo' => self::PIECE])->assertStatus(201)->assertJsonPath('send', ['taken' => false, 'reason' => $reason, 'message' => $message]);
            $key = (string) $replaced->json('key');
            $this->current($key)->assertStatus(200);
        }
        $this->assertCount(10, $this->building->calls);

        $trail = (string) json_encode(DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $keyId)->where('action', 'updated')->get(), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('http://192.0.2.1:8437/setUp', $trail, 'Each send is recorded on the key, with where it went.');
        $this->assertStringContainsString('pastFirstHour', $trail, 'And why it was not taken.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs', 'hook_outbox', 'idempotency_keys'], substr($key, (int) strrpos($key, '_') + 1)), 'The key\'s text is in no table.');
    }

    public function test_the_key_made_is_saved_before_it_is_sent_so_the_piece_finds_it_when_it_checks_it(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);
        $this->pieceChecksTheKey();

        $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(201)->assertJsonPath('send', ['taken' => true, 'reason' => null, 'message' => null]);
    }

    public function test_the_key_replaced_is_saved_before_it_is_sent_so_the_piece_finds_it_when_it_checks_it(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);
        $keyId = (string) $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(201)->json('integrationKey.id');
        $this->pieceChecksTheKey();

        $this->replace($admin['headers'], $keyId, ['sendTo' => self::PIECE])->assertStatus(201)->assertJsonPath('send', ['taken' => true, 'reason' => null, 'message' => null]);
        $trail = (string) json_encode(DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $keyId)->where('action', 'updated')->get(), JSON_UNESCAPED_SLASHES);
        $this->assertSame(2, substr_count($trail, 'keyTaken'), 'Each send is still recorded, after it, in a change of its own.');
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
        $this->assertCount(2, $this->building->calls, 'Only the send the fake took called the piece: its question, then the key.');
    }

    public function test_no_key_is_made_unless_the_piece_answers_that_it_will_take_one(): void
    {
        $log = new MemoryLogger;
        $this->app->when(HardwareKeySend::class)->needs(LoggerInterface::class)->give(static fn (): MemoryLogger => $log);
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);
        $keys = (new IntegrationKey)->newQuery()->count();
        $answers = [
            [new OutboundAnswer(403), 403, 'The reader is past its first hour. Restart it, or switch it off and on, then send again.'],
            [new OutboundAnswer(null, 'noAnswer'), null, 'No reader answered at that address. Check the address and that it is switched on.'],
            [new OutboundAnswer(200), null, 'No reader answered at that address. Check the address and that it is switched on.'],
        ];
        foreach ($answers as [$answer, $status, $message]) {
            $this->building->answer($answer);
            $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(400)->assertJsonPath('error.fields.sendTo', $message);
            $this->assertSame('GET', array_last($this->building->calls)['method'] ?? null, 'Nothing is sent after a question the piece did not answer yes.');
        }
        $this->assertCount(3, $this->building->calls);
        $this->assertSame($keys, (new IntegrationKey)->newQuery()->count(), 'No key is made.');

        $this->assertSame([[$pieceId, 'http://192.0.2.1:8437/setUp', 403], [$pieceId, 'http://192.0.2.1:8437/setUp', null], [$pieceId, 'http://192.0.2.1:8437/setUp', 200]], array_map(static fn (array $record): array => [$record['context']['hardwareId'], $record['context']['asked'], $record['context']['status']], array_values(array_filter($log->entries(), static fn (array $record): bool => $record['level'] === 'warning' && $record['message'] === 'Hardware did not say it will take a key'))), 'Each refusal is told to the log, with the address asked and what it answered.');

        // Replacing a key asks the piece first too.
        $keyId = (string) $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => self::PIECE])->assertStatus(201)->json('integrationKey.id');
        $this->building->answer(new OutboundAnswer(403));
        $this->replace($admin['headers'], $keyId, ['sendTo' => self::PIECE])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'The reader is past its first hour. Restart it, or switch it off and on, then send again.');
        $this->assertSame($keys + 1, (new IntegrationKey)->newQuery()->count(), 'The refused replace made no key.');
        $this->assertSame(1, (new IntegrationKey)->newQuery()->where('public_id', $keyId)->whereNull('revoked_at')->count(), 'And left the working key as it was.');
    }

    public function test_an_address_that_is_not_an_ipv4_address_is_refused_in_words_of_its_own(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);

        $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => '192.0.2.1'])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'That isn\'t an IP address. Type one like 192.0.2.1.');
        $this->assertSame([], $this->building->calls);
    }

    public function test_an_address_outside_the_buildings_network_is_refused_by_the_real_check(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $pieceId = $this->addLegacyReader($admin['headers']);
        PlainHttpSetting::set(true);
        $keys = (new IntegrationKey)->newQuery()->count();

        $this->setUpWithKey($admin['headers'], $pieceId, HardwareType::LegacyReader, ['sendTo' => '192.0.2.1'])->assertStatus(400)->assertJsonPath('error.fields.sendTo', 'That address isn\'t on the building\'s network.');
        $this->assertSame($keys, (new IntegrationKey)->newQuery()->count(), 'No key is made.');
    }

    /**
     * Have the piece do what a real one does when it is sent a key: check it at once with the server, on a
     * connection of its own, as its call to the read of who is calling reaches the server, and take it only
     * where the server finds it live. A key still inside the call's open transaction is not there to find.
     */
    private function pieceChecksTheKey(): void
    {
        $databases = $this->app->make(DatabaseManager::class);
        $default = $databases->getDefaultConnection();
        config(['database.connections.piece' => config('database.connections.'.$default)]);
        $this->building->listener = function (string $address, string $body) use ($databases, $default): OutboundAnswer {
            $sent = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $key = is_array($sent) && is_string($sent['key'] ?? null) ? $sent['key'] : '';
            $databases->setDefaultConnection('piece');
            try {
                $live = $this->app->make(IntegrationKeyService::class)->liveKeyOf($key) !== null;
            } finally {
                $databases->setDefaultConnection($default);
            }

            return new OutboundAnswer($live ? 204 : 422);
        };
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
