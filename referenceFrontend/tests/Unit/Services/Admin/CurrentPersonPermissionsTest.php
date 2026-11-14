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
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

final class CurrentPersonPermissionsTest extends TestCase
{
    private const string PERSON_ID = 'Person0000000000000000001';

    public function test_every_page_of_the_persons_permissions_is_read_once_a_request(): void
    {
        $transport = new FakeApiTransport([
            [200, self::token()],
            [200, self::permissionPage(['system.job.view'], 'secondPage')],
            [200, self::permissionPage(['system.log.view'], null)],
        ]);
        $permissions = $this->permissions($transport, signedIn: true);

        $this->assertTrue($permissions->holds(PermissionKey::SystemJobView));
        $this->assertTrue($permissions->holds(PermissionKey::SystemLogView));
        $this->assertFalse($permissions->holds(PermissionKey::SystemSettingView));
        $this->assertSame([
            ['method' => 'GET', 'path' => '/api/v1/tokens/current'],
            ['method' => 'GET', 'path' => '/api/v1/people/'.self::PERSON_ID.'/permissions'],
            ['method' => 'GET', 'path' => '/api/v1/people/'.self::PERSON_ID.'/permissions'],
        ], $transport->calls);
        $this->assertSame(['limit' => '200'], $transport->sent[1]['query']);
        $this->assertSame(['cursor' => 'secondPage', 'limit' => '200'], $transport->sent[2]['query']);
    }

    public function test_nobody_signed_in_holds_nothing_and_the_api_is_not_asked(): void
    {
        $transport = new FakeApiTransport;

        $this->assertFalse($this->permissions($transport, signedIn: false)->holds(PermissionKey::SystemJobView));
        $this->assertSame([], $transport->calls);
    }

    public function test_a_refusal_leaves_the_person_holding_nothing_and_says_why_in_the_log(): void
    {
        $log = new MemoryLogger;
        $transport = new FakeApiTransport([[200, self::token()], [403, self::refusal('permissionMissing')]]);

        $this->assertFalse($this->permissions($transport, signedIn: true, log: $log)->holds(PermissionKey::SystemJobView));
        $this->assertStringContainsString('permissionMissing', (string) json_encode($log->entries()));
    }

    public function test_an_answer_the_client_cannot_read_leaves_the_person_holding_nothing(): void
    {
        $transport = new FakeApiTransport([[200, '{"personId": 7}']]);

        $this->assertFalse($this->permissions($transport, signedIn: true)->holds(PermissionKey::SystemJobView));
    }

    /**
     * The service over a transport, for a person signed in or nobody.
     *
     * @param  FakeApiTransport  $transport  The API.
     * @param  bool  $signedIn  Whether a person is signed in.
     * @param  ?MemoryLogger  $log  The log; one of its own when null.
     */
    private function permissions(FakeApiTransport $transport, bool $signedIn, ?MemoryLogger $log = null): CurrentPerson
    {
        $now = CarbonImmutable::now();
        $store = new MemorySignInStore($signedIn ? new TokenGrant('access', 'refresh', $now->getTimestamp() + 600) : null);

        return new CurrentPerson(new ApiClient($transport), new SignedInSession($store, new FakeAuthorizationServer, new FixedClock($now)), $log ?? new MemoryLogger);
    }

    /**
     * The token as readCurrentToken answers it.
     */
    private static function token(): string
    {
        return (string) json_encode([
            'personId' => self::PERSON_ID,
            'clientId' => 'Client0000000000000000001',
            'personalTokenId' => null,
            'scope' => 'everything',
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time()),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'signInSessionId' => 'Session000000000000000001',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => null,
        ]);
    }

    /**
     * A page of permissions as listPersonPermissions answers it.
     *
     * @param  list<string>  $keys  The permissions.
     * @param  ?string  $nextCursor  The cursor for the next page.
     */
    private static function permissionPage(array $keys, ?string $nextCursor): string
    {
        return (string) json_encode([
            'items' => array_map(static fn (string $key): array => ['permission' => $key, 'roles' => [['id' => 'Role00000000000000000001', 'name' => 'Sample role']], 'limitedTo' => [], 'heldInGoodStanding' => false], $keys),
            'nextCursor' => $nextCursor,
        ]);
    }

    /**
     * A refusal as the API answers it.
     *
     * @param  string  $code  Its code.
     */
    private static function refusal(string $code): string
    {
        return (string) json_encode(['error' => ['code' => $code, 'message' => 'Refused.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]]);
    }
}
