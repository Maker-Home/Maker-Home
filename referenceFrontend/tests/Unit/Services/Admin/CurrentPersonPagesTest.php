<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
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

/**
 * The current person's pages hold what the read of who is calling answers and ask nothing else, and nobody signed in or
 * a refused token holds nothing.
 */
final class CurrentPersonPagesTest extends TestCase
{
    private const string PERSON_ID = 'PersonId';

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
        $this->currentToken(['system.plugin.view', 'system.pluginSetting.view', 'system.importRun.view']);
        $person = $this->permissions(signedIn: true);

        $this->assertTrue($person->mayCall('listPlugins'));
        $this->assertTrue($person->mayCall('listImportRuns'));
        $this->assertFalse($person->mayCall('enablePlugin'));
        $this->assertSame('Sample Person', $person->name());
        $this->assertSame(['GET /api/v1/tokens/current'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls));
        $this->assertSame([], $this->api->callsTo('GET', self::PERMISSIONS_PATH));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID));
    }

    public function test_nobody_signed_in_holds_nothing_and_the_api_is_not_asked(): void
    {
        $this->assertFalse($this->permissions(signedIn: false)->mayCall('listPlugins'));
        $this->assertSame([], $this->api->calls);
    }

    public function test_a_refused_token_holds_nothing(): void
    {
        $this->api->respond('GET', '/api/v1/tokens/current', 401, ['error' => ['code' => 'noCredential', 'message' => 'Sign in.', 'devMessage' => 'No token.', 'fields' => new \stdClass]]);

        $this->assertFalse($this->permissions(signedIn: true)->mayCall('listPlugins'));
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
        $this->api->respond('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"rad832b8113b22a9ce899ae139637940d"',
            'person' => ['id' => self::PERSON_ID, 'etag' => '"r8c72afac02d88b70dbc509dc5f40f718"', 'name' => 'Sample Person'], 'signInAddress' => null, 'grantedPermissions' => $held, 'clientId' => 'ClientId', 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => CarbonImmutable::now()->utc()->addMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'signInSessionId' => 'SessionI',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesSessions' => false, 'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
    }
}
