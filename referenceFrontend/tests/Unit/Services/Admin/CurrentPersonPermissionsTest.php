<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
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

/**
 * The current person's permissions come from the one read of who is calling once a request, and a refusal or an answer
 * the client cannot read leaves the person holding nothing, said in the log.
 */
final class CurrentPersonPermissionsTest extends TestCase
{
    private const string PERSON_ID = 'Person00';

    public function test_the_keys_name_and_address_come_from_the_one_read_of_who_is_calling_once_a_request(): void
    {
        $transport = new FakeApiTransport([[200, self::token(['system.job.view', 'system.scheduledJob.view', 'system.logEntry.view'])]]);
        $permissions = $this->permissions($transport, signedIn: true);

        $this->assertTrue($permissions->mayCall('listJobQueueItems'));
        $this->assertTrue($permissions->mayCall('listLogEntries'));
        $this->assertFalse($permissions->mayCall('listSettings'));
        $this->assertSame('Sample Person', $permissions->name());
        $this->assertSame('sample.person@example.org', $permissions->signInAddress());
        $this->assertSame(self::PERSON_ID, $permissions->id());
        $this->assertSame([['method' => 'GET', 'path' => '/api/v1/tokens/current']], $transport->calls);
    }

    public function test_nobody_signed_in_holds_nothing_and_the_api_is_not_asked(): void
    {
        $transport = new FakeApiTransport;

        $this->assertFalse($this->permissions($transport, signedIn: false)->mayCall('listJobQueueItems'));
        $this->assertSame([], $transport->calls);
    }

    public function test_a_refusal_leaves_the_person_holding_nothing_and_says_why_in_the_log(): void
    {
        $log = new MemoryLogger;
        $transport = new FakeApiTransport([[403, self::refusal('scopeExcludes')]]);
        $permissions = $this->permissions($transport, signedIn: true, log: $log);

        $this->assertFalse($permissions->mayCall('listJobQueueItems'));
        $this->assertFalse($permissions->mayCall('listLogEntries'));
        $this->assertNull($permissions->name());
        $this->assertStringContainsString('scopeExcludes', (string) json_encode($log->entries()));
        $this->assertCount(1, $transport->calls);
    }

    public function test_an_answer_the_client_cannot_read_leaves_the_person_holding_nothing(): void
    {
        $transport = new FakeApiTransport([[200, '{"personId": 7}']]);

        $this->assertFalse($this->permissions($transport, signedIn: true)->mayCall('listJobQueueItems'));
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
     *
     * @param  list<string>  $held  The permission keys the person holds.
     */
    private static function token(array $held): string
    {
        return (string) json_encode([
            'etag' => '"r6e9ed0d5d237c0a643ce0e44884cc0c2"',
            'person' => ['id' => self::PERSON_ID, 'etag' => '"r5fecdb468c2222da202704825f334dcf"', 'name' => 'Sample Person'],
            'signInAddress' => 'sample.person@example.org',
            'grantedPermissions' => $held,
            'clientId' => 'Client00',
            'personalTokenId' => null,
            'scopes' => ['everything'],
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time()),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'signInSessionId' => 'Sess0001',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => null,
            'teaching' => false,
            'schedulesSessions' => false,
            'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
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
