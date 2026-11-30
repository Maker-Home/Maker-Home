<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\Settings\SettingsStore;
use App\Support\Hardware\HardwareSettings;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Queues\QueueFact;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\Hardware\PlainHttpSetting;

/**
 * Plain HTTP for legacy hardware (docs/design.md SEC-68, SEC-54, SEC-60, SEC-28, HW-2, P6). Not secure,
 * known, and kept only until the legacy hardware is removed.
 *
 * A request with no TLS on a listener not named `direct`, or on none, is held to the rule: only the access
 * check, the read of who is calling and the health report are taken, each exactly as written, and only from
 * a working key of legacy hardware, alone, from the building's network, while the setting is on. Anything
 * else is refused `httpsRequired` before its input is read, and a working key refused so is counted and
 * alerts, the key kept. Over HTTPS, and on a `direct` listener, a legacy key is a key like any other, and
 * holds the access check alone. The setting is refused on while no legacy hardware is left, and turns itself
 * off in the change that revokes or retires the last. The type is placed at an area alone, reads access
 * cards alone, takes no release and no screen, and is put in a demonstration and unlocked as any piece.
 */
final class LegacyPlainHttpTest extends AreasTestCase
{
    /** An address outside the building's network. */
    private const string OUTSIDE = '192.0.2.1';

    public function test_each_of_the_three_is_taken_from_a_legacy_key_while_on_and_refused_while_off(): void
    {
        $legacy = $this->legacyReader($this->manager()['headers']);
        PlainHttpSetting::set(true);
        $this->onPlainListener();

        $this->current($legacy['key'])->assertStatus(200)->assertJsonPath('hardware.id', $legacy['id'])->assertJsonPath('hardware.type', 'legacyReader');
        $this->checkWith($legacy['key'], $this->app->make(AccessCardFixture::class)->newNumber())->assertStatus(200)->assertJsonPath('allowed', false);
        $this->health($legacy['key'])->assertStatus(204);

        PlainHttpSetting::set(false);

        foreach ([$this->current($legacy['key']), $this->checkWith($legacy['key'], $this->app->make(AccessCardFixture::class)->newNumber()), $this->health($legacy['key'])] as $refused) {
            $this->assertRefused($refused);
        }
        $this->onPlainListener('direct');
        $this->callOperation('GET', '/api/v1/hardware/'.$legacy['id'], headers: $this->manager()['headers'])->assertStatus(200)->assertJsonPath('state', 'online');
    }

    public function test_every_caller_but_a_working_legacy_key_alone_from_the_building_is_refused_before_its_input(): void
    {
        $manager = $this->manager();
        $legacy = $this->legacyReader($manager['headers']);
        $reader = $this->reader($manager['headers']);
        $general = $this->makeKey($this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'], ['access.access.check']);
        $frontend = $this->makeKey($this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState])['headers'], ['system.callerAddress.state']);
        $token = $this->callers->signedIn()['headers'];
        PlainHttpSetting::set(true);
        $this->onPlainListener();

        $this->assertRefused($this->emptyCheck([]), 'No credential.');
        $this->assertRefused($this->emptyCheck($token), 'A person\'s token.');
        $this->assertRefused($this->emptyCheck([...$token, ...$this->withKey($legacy['key'])]), 'A legacy key beside a person\'s token.');
        $this->assertRefused($this->emptyCheck($this->withKey($reader['key'])), 'A reader\'s key.');
        $this->assertRefused($this->emptyCheck($this->withKey($general['key'])), 'A key with no hardware.');
        $this->assertRefused($this->emptyCheck(['MH-Integration-Key' => $frontend['key'], 'MH-Caller-Key' => $legacy['key'], 'MH-Caller-Address' => $this->address]), 'A key a frontend carries.');
        $this->emptyCheck($this->withKey('mhk_'.str_repeat('a', 12).'_'.str_repeat('b', 43)))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->onPlainListener(address: self::OUTSIDE);
        $this->emptyCheck($this->withKey($legacy['key']))->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        $this->clearNetworks($legacy['keyId']);
        $this->assertRefused($this->emptyCheck($this->withKey($legacy['key'])), 'A key whose networks were cleared, from outside the building.');
        $this->onPlainListener();
        $this->emptyCheck($this->withKey($legacy['key']))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        BuildingNetwork::set([]);
        $this->assertRefused($this->emptyCheck($this->withKey($legacy['key'])), 'An empty building network.');
    }

    public function test_a_working_key_refused_is_counted_and_alerts_once_and_nothing_is_counted_without_a_key(): void
    {
        $manager = $this->manager();
        $legacy = $this->legacyReader($manager['headers']);
        $reader = $this->reader($manager['headers']);
        $readerKeyId = (string) $this->stored(IntegrationKey::class)->whereNull('revoked_at')->whereIn('hardware_id', $this->stored(Hardware::class)->where('public_id', $reader['id'])->select('id'))->value('public_id');
        $frontend = $this->makeKey($this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState])['headers'], ['system.callerAddress.state']);
        $token = $this->callers->signedIn()['headers'];
        PlainHttpSetting::set(false);
        $this->onPlainListener();

        $this->assertRefused($this->current($legacy['key']));
        $this->assertRefused($this->current($reader['key']));
        $this->assertRefused($this->emptyCheck([]));
        $this->assertRefused($this->emptyCheck($token));
        $this->assertSame(1, $this->counted($legacy['keyId'].' '.$this->address));
        $this->assertSame(1, $this->counted($readerKeyId.' '.$this->address));
        $alerts = $this->app->make(SecurityAlerts::class);
        $first = $alerts->itemId(SecurityEventType::PlainHttpRefused, null, null, $legacy['keyId'].' '.$this->address);
        $this->assertNotNull($first, 'It alerts at the first.');

        $this->assertRefused($this->emptyCheck([...$token, ...$this->withKey($legacy['key'])]));
        $this->assertSame(2, $this->counted($legacy['keyId'].' '.$this->address), 'A token beside a key is counted by the key.');
        $this->assertRefused($this->emptyCheck(['MH-Integration-Key' => $frontend['key'], 'MH-Caller-Key' => $legacy['key'], 'MH-Caller-Address' => $this->address]));
        $this->assertSame([3, 1], [$this->counted($legacy['keyId'].' '.$this->address), $this->counted($frontend['id'].' '.$this->address)], 'A carried key and the frontend\'s are each counted.');
        $this->assertSame(5, (int) DB::table('security_events')->where('type', SecurityEventType::PlainHttpRefused->value)->where('subject', 'like', '% '.$this->address)->sum('count'), 'A call with no key and a person\'s token alone count nothing.');
        $this->assertSame($first->value, $alerts->itemId(SecurityEventType::PlainHttpRefused, null, null, $legacy['keyId'].' '.$this->address)?->value, 'Three counts are one alert.');
        $this->assertCount(1, array_filter($alerts->items(), static fn (QueueFact $item): bool => $item->recordId->value === $first->value), 'It alerts once.');
        $this->assertInstanceOf(IntegrationKey::class, $this->app->make(IntegrationKeyService::class)->liveKeyOf($legacy['key']), 'The key is kept.');
    }

    public function test_only_the_three_exactly_as_written_reach_the_server_and_no_key_is_looked_up_for_another(): void
    {
        $legacy = $this->legacyReader($this->manager()['headers']);
        PlainHttpSetting::set(true);
        $this->onPlainListener();
        $wrong = $this->withKey('mhk_'.str_repeat('a', 12).'_'.str_repeat('b', 43));

        foreach ([
            ['HEAD', '/api/v1/integrationKeys/current'],
            ['POST', '/api/v1/integrationKeys/current'],
            ['GET', '/api/v1/integrationKeys/current/'],
            ['GET', '/api/v1/integrationKeys/%63urrent'],
            ['GET', '/api/v1/integrationKeys/./current'],
            ['GET', '/api/v1//integrationKeys/current'],
            ['GET', '/api/v1/integrationKeys/current?x=1'],
        ] as [$method, $path]) {
            $this->assertSame('no-store', $this->raw($method, $path, $wrong)->headers->get('Cache-Control'), 'A refusal of step 1 is not stored.');
            foreach ([$this->withKey($legacy['key']), $wrong] as $headers) {
                $answer = $this->raw($method, $path, $headers);
                $method === 'HEAD' ? $this->assertSame(403, $answer->status(), $method.' '.$path) : $this->assertRefused($answer, $method.' '.$path.', no key looked up');
            }
        }
        foreach ([['X-HTTP-Method-Override' => 'OPTIONS'], ['X-HTTP-Method-Override' => 'PUT']] as $override) {
            $this->assertRefused($this->raw('POST', '/api/v1/access/check', [...$this->withKey($legacy['key']), ...$override]), 'A POST that asks for another method by a header.');
        }
        $this->assertRefused($this->raw('POST', '/api/v1/access/check', $this->withKey($legacy['key']), ['_method' => 'PUT']), 'A POST that asks for another method by a field.');
        $this->current($legacy['key'])->assertStatus(200);
    }

    public function test_a_plain_request_on_no_listener_or_an_unknown_one_is_held_and_one_on_direct_or_with_tls_is_not(): void
    {
        $manager = $this->manager();
        $this->legacyReader($manager['headers']);
        PlainHttpSetting::set(true);

        foreach ([null, 'unknown', 'legacyHardware'] as $listener) {
            $this->onPlainListener($listener);
            $this->assertRefused($this->callOperation('GET', '/api/v1/hardware', headers: $manager['headers']), 'Listener '.var_export($listener, true).'.');
        }
        $this->assertRefused($this->callOperation('GET', '/api/v1/hardware', headers: [...$manager['headers'], 'MH-Listener' => 'direct', 'HTTPS' => 'on']), 'A header changes nothing.');

        $this->onPlainListener('direct');
        $this->callOperation('GET', '/api/v1/hardware', headers: $manager['headers'])->assertStatus(200);
        $this->onPlainListener(tls: true);
        $this->callOperation('GET', '/api/v1/hardware', headers: $manager['headers'])->assertStatus(200);
    }

    public function test_a_legacy_key_holds_the_check_alone_whatever_it_was_given_and_over_https_is_a_key_like_any_other(): void
    {
        $manager = $this->manager();
        $legacy = $this->legacyReader($manager['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$legacy['keyId'], headers: $this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'])->assertStatus(200);
        $piece = $this->stored(Hardware::class)->where('public_id', $legacy['id'])->sole();
        $key = DeviceKeys::make($this->app, $piece, $this->app->make(PersonFixture::class)->person()->publicId(), [Permission::AccessAccessCheck, Permission::AccessPresenceView])->text->text();
        PlainHttpSetting::set(false);

        $this->current($key)->assertStatus(200)->assertJsonPath('permissionsHeld', ['access.access.check']);
        $this->callOperation('GET', '/api/v1/presences', headers: $this->withKey($key))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->checkWith($key, $this->app->make(AccessCardFixture::class)->newNumber())->assertStatus(200)->assertJsonPath('allowed', false);
    }

    public function test_the_setting_is_refused_on_with_no_legacy_hardware_in_use_and_taken_with_a_piece_that_holds_no_key_yet(): void
    {
        $manager = $this->manager();
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        PlainHttpSetting::noneLeft();

        $this->turnOn($admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.value', 'You can\'t turn this on until a piece of legacy hardware is added.');

        $retired = $this->legacyReader($manager['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $manager['headers'])->assertStatus(200);
        $this->turnOn($admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        // A piece added, with no key yet, is in use: it is set up after, by a key sent to it (HW-4).
        $this->addLegacyReader($manager['headers']);
        $this->turnOn($this->admin([Permission::SystemSettingView])['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $entries = $this->settingEntries();
        $this->turnOn($admin['headers'])->assertStatus(200)->assertJsonPath('value', true);
        $this->assertSame($entries + 1, $this->settingEntries(), 'Turning it on is audited.');
    }

    public function test_revoking_the_last_working_key_or_retiring_the_last_legacy_piece_turns_the_setting_off_in_the_same_change(): void
    {
        $manager = $this->manager();
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));

        PlainHttpSetting::noneLeft();
        $revoked = $this->legacyReader($manager['headers']);
        PlainHttpSetting::set(true);
        $entries = $this->settingEntries();
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$revoked['keyId'], headers: $admin['headers'])->assertStatus(200);
        $this->assertFalse($this->isOn(), 'Revoking the last turns it off.');
        $this->assertSame($entries + 1, $this->settingEntries(), 'Turning it off is audited.');

        $retired = $this->legacyReader($manager['headers']);
        PlainHttpSetting::set(true);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $manager['headers'])->assertStatus(200);
        $this->assertFalse($this->isOn(), 'Retiring the last turns it off.');
        PlainHttpSetting::noneLeft();
        $keyless = $this->addLegacyReader($manager['headers']);
        PlainHttpSetting::set(true);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$keyless, headers: $manager['headers'])->assertStatus(200);
        $this->assertFalse($this->isOn(), 'Retiring the last in use, which held no key, turns it off.');
    }

    public function test_the_setting_stays_on_while_any_is_left_and_when_a_revoke_is_rolled_back(): void
    {
        $manager = $this->manager();
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        PlainHttpSetting::noneLeft();
        $first = $this->legacyReader($manager['headers']);
        $second = $this->legacyReader($manager['headers']);
        PlainHttpSetting::set(true);

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$first['keyId'], headers: $admin['headers'])->assertStatus(200);
        $this->assertTrue($this->isOn(), 'One of two leaves it on.');

        $this->callOperation('POST', '/api/v1/integrationKeys/'.$second['keyId'].'/replace', headers: $admin['headers'])->assertStatus(201);
        $this->assertTrue($this->isOn(), 'Replacing the last leaves it on.');

        $key = $this->stored(IntegrationKey::class)->where('public_id', $second['keyId'])->sole();
        try {
            DB::transaction(function () use ($key): void {
                $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): bool => $this->revokeOf($key));
                $this->assertFalse($this->isOn());

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }
        $this->assertTrue($this->isOn(), 'A revoke rolled back leaves it on.');

        $ended = $this->endingLegacyReader($manager['headers']);
        $this->travel(2)->hours();
        $this->current($ended)->assertStatus(401);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$second['keyId'], headers: $this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'])->assertStatus(200);
        $this->assertTrue($this->isOn(), 'A key past its end still counts as left.');
    }

    public function test_the_type_is_at_an_area_alone_reads_access_cards_alone_takes_no_release_or_screen_and_is_demonstrated_and_unlocked(): void
    {
        $manager = $this->manager();
        $toolId = $this->tool($manager['headers']);
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door', 'type' => 'legacyReader', 'location' => ['type' => 'tool', 'id' => $toolId]], $manager['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door', 'type' => 'legacyReader', 'credentialTypes' => ['badge']], $manager['headers'])->assertStatus(400)->assertJsonPath('error.fields.credentialTypes', 'This type of hardware can\'t read that type of credential.');
        $legacy = $this->legacyReader($manager['headers']);
        $this->callOperation('GET', '/api/v1/hardware/'.$legacy['id'], headers: $manager['headers'])->assertStatus(200)->assertJsonPath('credentialTypes', ['accessCard']);

        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$legacy['id'].'/credentialTypes', ['credentialTypes' => ['accessCard', 'classPass']], $manager['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$legacy['id'].'/credentialTypes', ['credentialTypes' => ['accessCard']], $manager['headers'])->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$legacy['id'].'/screen', ['layout' => 'whosHere', 'values' => new \stdClass], $manager['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationWithBody('PUT', '/api/v1/hardwareTypes/legacyReader/releases/1.0.0', 'program', 'application/octet-stream', $this->admin(self::everyPermissionOf([Area::Access]))['headers'])->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$legacy['id'].'/startDemonstration', ['name' => 'frontDoor'], $manager['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$legacy['id'].'/endDemonstration', headers: $manager['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$legacy['id'].'/unlock', ['seconds' => 600], $manager['headers'])->assertStatus(200);
    }

    /**
     * Assert a request was refused as plain HTTP is refused.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $message  What it was.
     */
    private function assertRefused(TestResponse $response, string $message = ''): void
    {
        $this->assertSame([403, 'httpsRequired', 'This can\'t be done over plain HTTP.'], [$response->status(), $response->json('error.code'), $response->json('error.message')], $message);
    }

    /**
     * A call sent as it is, over plain HTTP, its address as given and not tidied, with no check of its answer
     * against the contract: a HEAD's has no body.
     *
     * @param  string  $method  The method.
     * @param  string  $path  The address, as sent.
     * @param  array<string, string>  $headers  The headers.
     * @param  array<string, string>  $form  Fields of a form body.
     * @return TestResponse<Response>
     */
    private function raw(string $method, string $path, array $headers, array $form = []): TestResponse
    {
        $request = Request::create('http://localhost'.$path, $method, $form, [], [], [...$this->serverVariables, ...$this->transformHeadersToServerVars(['Accept' => 'application/json', ...$headers])]);

        /** @var Response $answer */
        $answer = $this->app->make(HttpKernel::class)->handle($request);

        return TestResponse::fromBaseResponse($answer);
    }

    /**
     * The access check with an access card's number, as a start.
     *
     * @param  string  $key  The key's text.
     * @param  string  $number  The card's number.
     * @return TestResponse<Response>
     */
    private function checkWith(string $key, string $number): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $number, 'action' => 'start'], $this->withKey($key));
    }

    /**
     * The access check with an empty body, which is malformed where its input is read.
     *
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function emptyCheck(array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', [], $headers);
    }

    /**
     * A health report with no port.
     *
     * @param  string  $key  The key's text.
     * @return TestResponse<Response>
     */
    private function health(string $key): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '1.0.0', 'faults' => [], 'hookPort' => null], $this->withKey($key));
    }

    /**
     * Turn the setting on through its operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function turnOn(array $as): TestResponse
    {
        $path = '/api/v1/settings/'.HardwareSettings::PLAIN_HTTP_ENABLED;

        return $this->callOperation('PUT', $path, ['value' => true], $this->withTagOf($path, $as));
    }

    /**
     * Whether the setting is on, as stored.
     */
    private function isOn(): bool
    {
        $settings = $this->app->make(SettingsStore::class);

        return $settings->storedValue($settings->declared(HardwareSettings::PLAIN_HTTP_ENABLED) ?? throw new \LogicException('Declared.')) === true;
    }

    /**
     * How many audit entries the trail holds about the setting.
     */
    private function settingEntries(): int
    {
        return DB::table('audit_entries')->where('record_type', 'setting')->whereIn('record_public_id', DB::table('settings')->select('public_id')->where('name', HardwareSettings::PLAIN_HTTP_ENABLED))->count();
    }

    /**
     * How many refusals over plain HTTP one subject has counted.
     *
     * @param  string  $subject  The key's id and the address.
     */
    private function counted(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::PlainHttpRefused->value)->where('subject', $subject)->sum('count');
    }

    /**
     * Clear a key's allowed networks, so it is used from anywhere.
     *
     * @param  string  $keyId  The key's id.
     */
    private function clearNetworks(string $keyId): void
    {
        $key = $this->stored(IntegrationKey::class)->where('public_id', $keyId)->sole();
        $cleared = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): IntegrationKey|Refusal => DB::transaction(fn (): IntegrationKey|Refusal => $this->app->make(IntegrationKeyService::class)->setAllowedNetworks($key, null)));
        $this->assertInstanceOf(IntegrationKey::class, $cleared);
    }

    /**
     * Revoke a key through the keys' own revoke.
     *
     * @param  IntegrationKey  $key  The key.
     */
    private function revokeOf(IntegrationKey $key): bool
    {
        $this->app->make(IntegrationKeyService::class)->revoke($key);

        return true;
    }

    /**
     * A legacy reader whose key ends in an hour: its key's text.
     *
     * @param  array<string, string>  $as  The admin's headers.
     */
    private function endingLegacyReader(array $as): string
    {
        $areaId = $this->area($as);
        $id = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door '.$this->ids->next()->value, 'type' => 'legacyReader', 'location' => ['type' => 'area', 'id' => $areaId]], $as)->assertStatus(201)->json('id');
        $piece = $this->stored(Hardware::class)->where('public_id', $id)->sole();
        $preset = $piece->typeOf()->preset();
        $maker = $this->app->make(PersonFixture::class)->person()->publicId();
        $made = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): MadeKey|Refusal => DB::transaction(fn (): MadeKey|Refusal => $this->app->make(IntegrationKeyService::class)->makeTied($piece, $piece->name, $preset->permissions, CarbonImmutable::now()->addHour(), $preset->heartbeatIntervalSeconds, $maker, null, $preset->allowedNetworks)));
        $this->assertInstanceOf(MadeKey::class, $made);

        return $made->text->text();
    }
}
