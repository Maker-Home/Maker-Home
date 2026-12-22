<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\KeyHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Hardware\BuildingNetwork;

/**
 * A key a frontend carries for a browser (docs/design.md HW-13, HW-2, HW-7, SEC-60, SEC-67, API-17): a
 * frontend sends a wall display's key, its screen showing who's here, in `MH-Caller-Key` beside its own.
 * With an address it states inside the building's network the call is the screen's, stamped as seen, with
 * the software its own program stated left as it was (INT-14, HW-15); with
 * one outside, or none, it is refused and counted against the key; the frontend's own key, where its
 * networks are set, is held to its own connection, and the screen's to the address stated for it. Any
 * working key may be carried: a general key is taken as the caller, held to its own networks against the
 * stated address. Beside a general key, beside a person's token, alone, or holding a revoked key, it is
 * refused as no credential and counted; `MH-Hardware-Key` is not read. The screen's key holds the roster's
 * permission and nothing else, whatever it was given, and reads its own state; a frontend's key gives it
 * nothing more.
 */
final class CallerKeyBehindFrontendTest extends HardwareTestCase
{
    /** The building's network in these tests. */
    private const string RANGE = '192.0.2.0/24';

    /** An address inside it, which a frontend states for its browser. */
    private const string INSIDE = '192.0.2.44';

    /** An address outside it. */
    private const string OUTSIDE = '198.51.100.44';

    public function test_beside_a_frontends_key_with_an_address_inside_the_call_is_the_screens_and_it_is_stamped_as_seen(): void
    {
        $admin = $this->manager();
        $screen = $this->screen($admin['headers']);
        $frontend = $this->frontendKey();
        BuildingNetwork::set([self::RANGE]);
        $this->travel(10)->minutes();
        $this->callOperation('GET', '/api/v1/hardware/'.$screen['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'offline');

        $current = $this->asBrowser('GET', '/api/v1/integrationKeys/current', $screen['key'], $frontend, self::INSIDE)->assertStatus(200);
        $this->asBrowser('GET', '/api/v1/presences', $screen['key'], $frontend, self::INSIDE)->assertStatus(200);

        $this->assertSame([$screen['id'], 'wallDisplay', ['access.presence.view']], [$current->json('hardware.id'), $current->json('hardware.type'), $current->json('grantedPermissions')]);
        $this->callOperation('GET', '/api/v1/hardware/'.$screen['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('state', 'online');
    }

    public function test_the_frontends_calls_for_the_screen_leave_the_software_its_own_program_stated(): void
    {
        $admin = $this->manager();
        $screen = $this->screen($admin['headers']);
        $frontend = $this->frontendKey();
        BuildingNetwork::set([self::RANGE, $this->address.'/128']);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: [...$this->withKey($screen['key']), 'User-Agent' => 'makerhome-wall-display/0.1.0'])->assertStatus(200);
        $this->travel(KeyHealth::STAMP_EVERY_SECONDS + 1)->seconds();

        $this->callOperationFromRead('GET', '/api/v1/presences', headers: ['MH-Integration-Key' => $frontend['key'], 'MH-Caller-Key' => $screen['key'], 'MH-Caller-Address' => self::INSIDE, 'User-Agent' => 'GuzzleHttp/7'])->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$screen['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertSame(['makerhome-wall-display', '0.1.0'], [$read->json('software.name'), $read->json('software.version')]);
        $this->assertSame('online', $read->json('state'));
    }

    public function test_an_address_outside_or_none_stated_is_refused_and_counted_against_the_screens_key(): void
    {
        $admin = $this->manager();
        $screen = $this->screen($admin['headers']);
        $frontend = $this->frontendKey();
        BuildingNetwork::set([self::RANGE, $this->address.'/128']);
        $keyId = $this->keyIdOf($screen['id']);

        $this->asBrowser('GET', '/api/v1/presences', $screen['key'], $frontend, self::OUTSIDE)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
        $this->asBrowser('GET', '/api/v1/presences', $screen['key'], $frontend, null)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        $this->assertSame(1, $this->counted(SecurityEventType::KeyAddressNotAllowed, $keyId.' '.self::OUTSIDE));
        $this->assertSame(1, $this->counted(SecurityEventType::KeyAddressNotAllowed, $keyId.' '.$this->address), 'The frontend\'s own connection, inside the list, is not what is held.');
        $this->current($screen['key'])->assertStatus(200)->assertJsonPath('hardware.id', $screen['id']);
    }

    public function test_the_frontends_own_key_is_held_to_its_connection_and_the_screens_to_the_address_it_states(): void
    {
        $admin = $this->manager();
        $screen = $this->screen($admin['headers']);
        $elsewhere = $this->frontendKey(['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['198.51.100.0/24']]]);
        $here = $this->frontendKey(['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => [$this->address]]]);
        BuildingNetwork::set([self::RANGE]);

        $this->asBrowser('GET', '/api/v1/presences', $screen['key'], $elsewhere, self::INSIDE)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');
        $this->asBrowser('GET', '/api/v1/presences', $screen['key'], $here, self::INSIDE)->assertStatus(200);
        $this->asBrowser('GET', '/api/v1/presences', $screen['key'], $here, self::OUTSIDE)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        $this->assertSame(1, $this->counted(SecurityEventType::KeyAddressNotAllowed, $elsewhere['id'].' '.$this->address));
        $this->assertSame(1, $this->counted(SecurityEventType::KeyAddressNotAllowed, $this->keyIdOf($screen['id']).' '.self::OUTSIDE));
    }

    public function test_beside_a_general_key_or_a_token_alone_or_holding_a_revoked_key_is_refused_and_counted(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Access]), Permission::SystemCallerAddressState]);
        $screen = $this->screen($admin['headers']);
        $revoked = $this->screen($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$this->keyIdOf($revoked['id']), headers: $admin['headers'])->assertStatus(200);
        $frontend = $this->frontendKey();
        $general = $this->makeKey($admin['headers'], ['access.access.check', 'access.toolSession.end']);
        $signedIn = $this->callers->signedIn()['headers'];
        BuildingNetwork::set([self::RANGE]);

        foreach ([
            'beside a general key' => [$screen['key'], ['MH-Integration-Key' => $general['key']], $this->address],
            "beside a person's token" => [$screen['key'], [...$signedIn, 'MH-Integration-Key' => $frontend['key']], self::INSIDE],
            'alone' => [$screen['key'], [], $this->address],
            'holding a revoked key' => [$revoked['key'], ['MH-Integration-Key' => $frontend['key']], self::INSIDE],
        ] as $case => [$carried, $headers, $countedAt]) {
            $before = $this->badCredentials($countedAt);
            $this->callOperation('GET', '/api/v1/presences', headers: [...$headers, 'MH-Caller-Key' => $carried, 'MH-Caller-Address' => self::INSIDE])
                ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->assertSame($before + 1, $this->badCredentials($countedAt), "{$case}: counted once, at the address the key beside it may state, or the connection's.");
        }
    }

    public function test_a_general_key_carried_is_the_caller_held_to_its_own_networks_against_the_stated_address(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $frontend = $this->frontendKey();
        $general = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.0/24']]]);
        $anywhere = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);

        $current = $this->asBrowser('GET', '/api/v1/integrationKeys/current', $anywhere['key'], $frontend, self::OUTSIDE)->assertStatus(200);
        $this->asBrowser('GET', '/api/v1/schedulableJobs', $anywhere['key'], $frontend, self::OUTSIDE)->assertStatus(200);
        $this->asBrowser('GET', '/api/v1/schedulableJobs', $general['key'], $frontend, '203.0.113.9')->assertStatus(200);
        $this->asBrowser('GET', '/api/v1/schedulableJobs', $general['key'], $frontend, self::OUTSIDE)->assertStatus(403)->assertJsonPath('error.code', 'addressNotAllowed');

        $this->assertSame([['system.job.view', 'system.scheduledJob.view'], null], [$current->json('grantedPermissions'), $current->json('hardware')], 'The carried key is the caller.');
        $this->assertSame(1, $this->counted(SecurityEventType::KeyAddressNotAllowed, $general['id'].' '.self::OUTSIDE), 'The carried key is held to its networks against the address stated for it.');
    }

    public function test_the_former_header_is_not_read_and_the_call_is_the_frontends_own(): void
    {
        $admin = $this->manager();
        $screen = $this->screen($admin['headers']);
        $frontend = $this->frontendKey();
        BuildingNetwork::set([self::RANGE]);

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => $frontend['key'], 'MH-Hardware-Key' => $screen['key'], 'MH-Caller-Address' => self::INSIDE])->assertStatus(200);

        $this->assertSame([['system.callerAddress.state'], null], [$read->json('grantedPermissions'), $read->json('hardware')]);
    }

    public function test_the_screens_key_holds_the_rosters_permission_alone_whatever_it_was_given_and_a_frontend_adds_nothing(): void
    {
        $admin = $this->manager();
        $screen = $this->screen($admin['headers']);
        $frontend = $this->frontendKey();
        BuildingNetwork::set([self::RANGE, $this->address.'/128']);
        $key = $this->stored(IntegrationKey::class)->where('public_id', $this->keyIdOf($screen['id']))->firstOrFail();
        DB::transaction(static function () use ($key): void {
            $key->permissions = ['access.presence.view', 'access.access.check', 'access.toolSession.end', 'members.person.view'];
            $key->save();
        });

        $this->assertSame([Permission::AccessPresenceView], HardwareType::WallDisplay->shapeShowing(HardwareLayout::WhosHere->value));
        $this->current($screen['key'])->assertStatus(200)->assertJsonPath('grantedPermissions', ['access.presence.view'])->assertJsonPath('hardware.inService', true);
        $this->callOperation('POST', '/api/v1/access/check', ['credential' => 'code_'.str_repeat('A', 43), 'action' => 'start'], $this->withKey($screen['key']))
            ->assertStatus(403)->assertJsonPath('error.permission', 'access.access.check');
        $this->asBrowser('GET', '/api/v1/people', $screen['key'], $frontend, self::INSIDE)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * A wall display added and set up through the operations, showing who's here: its id and its key.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return array{id: string, key: string}
     */
    private function screen(array $as): array
    {
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Screen '.$this->ids->next()->value, 'type' => 'wallDisplay'], $as)->assertStatus(201);
        $key = $this->keyFor((string) $added->json('id'));
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$added->json('id').'/screen', ['layout' => 'whosHere', 'values' => new \stdClass], $as)->assertStatus(200);

        return ['id' => (string) $added->json('id'), 'key' => $key];
    }

    /**
     * A frontend's key, made by an admin who may give it.
     *
     * @param  array<string, mixed>  $more  More fields of the body, such as its allowed networks.
     * @return array{id: string, key: string}
     */
    private function frontendKey(array $more = []): array
    {
        $maker = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);

        return $this->makeKey($maker['headers'], ['system.callerAddress.state'], $more);
    }

    /**
     * Call as a frontend does for a browser that holds a key of its own.
     *
     * @param  string  $method  The method.
     * @param  string  $uri  The path.
     * @param  string  $carried  The key it carries.
     * @param  array{id: string, key: string}  $frontend  The frontend's key.
     * @param  ?string  $stated  The address it states for the browser; null for none.
     * @return TestResponse<Response>
     */
    private function asBrowser(string $method, string $uri, string $carried, array $frontend, ?string $stated): TestResponse
    {
        return $this->callOperationFromRead($method, $uri, headers: [
            'MH-Integration-Key' => $frontend['key'],
            'MH-Caller-Key' => $carried,
            ...($stated === null ? [] : ['MH-Caller-Address' => $stated]),
        ]);
    }

    /**
     * The id of the key a piece of hardware holds now.
     *
     * @param  string  $hardwareId  The piece.
     */
    private function keyIdOf(string $hardwareId): string
    {
        $piece = $this->stored(Hardware::class)->where('public_id', $hardwareId)->firstOrFail();

        return (string) $this->stored(IntegrationKey::class)->where('hardware_id', $piece->id)->whereNull('revoked_at')->value('public_id');
    }

    /**
     * How many refusals of a type one subject has counted.
     *
     * @param  SecurityEventType  $type  The type.
     * @param  string  $subject  The subject.
     */
    private function counted(SecurityEventType $type, string $subject): int
    {
        return (int) DB::table('security_events')->where('type', $type->value)->where('subject', $subject)->sum('count');
    }

    /**
     * How many refused credentials have been counted at an address, an IPv6 one by its /64.
     *
     * @param  string  $address  The address.
     */
    private function badCredentials(string $address): int
    {
        $subject = str_contains($address, ':') ? implode(':', array_slice(explode(':', $address), 0, 4)).'::/64' : $address;

        return $this->counted(SecurityEventType::BadCredential, $subject);
    }
}
