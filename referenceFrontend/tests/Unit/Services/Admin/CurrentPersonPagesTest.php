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

    public function test_it_holds_what_the_read_of_who_is_calling_answers_and_asks_nothing_else(): void
    {
        $this->currentToken(['system.pluginFault.view', 'system.pluginSetting.view', 'system.importRun.view']);
        $person = $this->permissions(signedIn: true);

        $this->assertTrue($person->holds(PermissionKey::SystemPluginView));
        $this->assertTrue($person->holds(PermissionKey::SystemImportRunView));
        $this->assertFalse($person->holds(PermissionKey::SystemPluginManage));
        $this->assertSame('Sample Person', $person->name());
        $this->assertSame(['GET /api/v1/tokens/current'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls));
        $this->assertSame([], $this->api->callsTo('GET', self::PERMISSIONS_PATH));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID));
    }

    public function test_nobody_signed_in_holds_nothing_and_the_api_is_not_asked(): void
    {
        $this->assertFalse($this->permissions(signedIn: false)->holds(PermissionKey::SystemPluginView));
        $this->assertSame([], $this->api->calls);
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
     *
     * @param  list<string>  $held  The permission keys the person holds.
     */
    private function currentToken(array $held): void
    {
        $this->api->answer('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"rad832b8113b22a9ce899ae139637940d"',
            'personId' => self::PERSON_ID, 'personName' => 'Sample Person', 'signInAddress' => null, 'permissionsHeld' => $held, 'clientId' => 'ClientId00000000000001', 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => CarbonImmutable::now()->utc()->addMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'signInSessionId' => 'SessionId0000000000001',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesClasses' => false, 'onFamilyAccount' => false, 'member' => false, 'hasPhoto' => false, 'photoKeptAt' => null,
        ]);
    }
}
