<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;
use Tests\Support\ScriptedApiTransport;

final class CurrentPersonPagesTest extends TestCase
{
    private const string PERSON_ID = 'PersonId00000000000001';

    private const string PERMISSIONS_PATH = '/api/v1/people/'.self::PERSON_ID.'/permissions';

    private ScriptedApiTransport $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApiTransport;
    }

    public function test_it_holds_what_the_api_lists_for_the_tokens_person_over_every_page_read_once(): void
    {
        $this->currentToken();
        $this->api->answer('GET', self::PERMISSIONS_PATH, 200, ['items' => [self::item('system.plugin.view')], 'nextCursor' => 'second']);
        $this->api->answer('GET', self::PERMISSIONS_PATH, 200, ['items' => [self::item('system.import.view')], 'nextCursor' => null]);
        $permissions = $this->permissions(signedIn: true);

        $this->assertTrue($permissions->holds(PermissionKey::SystemPluginView));
        $this->assertTrue($permissions->holds(PermissionKey::SystemImportView));
        $this->assertFalse($permissions->holds(PermissionKey::SystemPluginManage));
        $calls = $this->api->callsTo('GET', self::PERMISSIONS_PATH);
        $this->assertCount(2, $calls);
        $this->assertSame(['limit' => '200'], $calls[0]['query']);
        $this->assertSame(['cursor' => 'second', 'limit' => '200'], $calls[1]['query']);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'));
    }

    public function test_nobody_signed_in_holds_nothing_and_the_api_is_not_asked(): void
    {
        $this->assertFalse($this->permissions(signedIn: false)->holds(PermissionKey::SystemPluginView));
        $this->assertSame([], $this->api->calls);
    }

    public function test_a_refused_list_holds_nothing(): void
    {
        $this->currentToken();
        $this->api->answer('GET', self::PERMISSIONS_PATH, 200, ['items' => [self::item('system.plugin.view')], 'nextCursor' => 'second']);
        $this->api->answer('GET', self::PERMISSIONS_PATH, 429, ['error' => ['code' => 'overLimit', 'message' => 'Not now.', 'devMessage' => 'Over the limit.', 'fields' => new \stdClass]]);

        $this->assertFalse($this->permissions(signedIn: true)->holds(PermissionKey::SystemPluginView));
    }

    public function test_a_refused_token_holds_nothing(): void
    {
        $this->api->answer('GET', '/api/v1/tokens/current', 401, ['error' => ['code' => 'noCredential', 'message' => 'Sign in.', 'devMessage' => 'No token.', 'fields' => new \stdClass]]);

        $this->assertFalse($this->permissions(signedIn: true)->holds(PermissionKey::SystemPluginView));
        $this->assertSame([], $this->api->callsTo('GET', self::PERMISSIONS_PATH));
    }

    /**
     * The reader over the scripted API.
     *
     * @param  bool  $signedIn  Whether a person is signed in.
     */
    private function permissions(bool $signedIn): CurrentPerson
    {
        $now = CarbonImmutable::now()->utc();
        $store = new MemorySignInStore($signedIn ? new TokenGrant('token', 'renewal', $now->getTimestamp() + 600) : null);

        return new CurrentPerson(new ApiClient($this->api), new SignedInSession($store, new FakeAuthorizationServer, new FixedClock($now)), new MemoryLogger);
    }

    /**
     * Script the token's answer.
     */
    private function currentToken(): void
    {
        $this->api->answer('GET', '/api/v1/tokens/current', 200, [
            'personId' => self::PERSON_ID, 'clientId' => 'ClientId00000000000001', 'personalTokenId' => null, 'scope' => 'everything',
            'issuedAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => CarbonImmutable::now()->utc()->addMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'signInSessionId' => 'SessionId0000000000001',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null,
        ]);
    }

    /**
     * One permission as `listPersonPermissions` answers it.
     *
     * @param  string  $permission  Its key.
     * @return array<string, mixed>
     */
    private static function item(string $permission): array
    {
        return ['permission' => $permission, 'roles' => [['id' => 'RoleId0000000000000001', 'name' => 'Sample role']], 'limitedTo' => [], 'heldInGoodStanding' => false];
    }
}
