<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerBalance;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalPerson;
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
 * The portal's person is read once for the token's person with the memberships and the balance, and nobody signed in, a
 * refused token or a record the client cannot read asks nothing more.
 */
final class PortalPersonTest extends TestCase
{
    private const string PERSON_ID = 'PersonId';

    private const string CHILD_ID = 'ChildId0';

    private ScriptedApiTransport $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApiTransport;
    }

    public function test_the_record_is_read_once_for_the_tokens_person_and_carries_the_memberships_and_the_balance(): void
    {
        $this->currentToken();
        $money = ['amount' => 0, 'currency' => 'USD'];
        $this->api->respond('GET', '/api/v1/people/'.self::PERSON_ID, 200, [
            'id' => self::PERSON_ID,
            'etag' => '"r1a659a37eab6ba520c928881ddbc730b"',
            'displayName' => 'Sample Member',
            'guardianOf' => [['id' => self::CHILD_ID, 'etag' => '"rce542bf7906e27337861bebb2f2f49dd"', 'name' => 'Sample Child']],
            'memberships' => [],
            'balance' => ['owed' => $money, 'overdue' => $money, 'inCredit' => ['amount' => 700, 'currency' => 'USD'], 'awaitingDecision' => $money],
        ]);
        $person = $this->person(signedIn: true);

        $record = $person->record();

        $this->assertInstanceOf(Person::class, $record);
        $this->assertSame($record, $person->record());
        $this->assertSame([], $person->memberships());
        $balance = $person->balance();
        $this->assertInstanceOf(LedgerBalance::class, $balance);
        $this->assertSame(700, $balance->inCredit->amount);
        $this->assertTrue($person->isGuardianOf(self::CHILD_ID));
        $this->assertFalse($person->isGuardianOf(self::PERSON_ID));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID.'/memberships'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID.'/balance'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'));
    }

    public function test_nobody_signed_in_is_nobody_and_the_api_is_not_asked(): void
    {
        $person = $this->person(signedIn: false);

        $this->assertNull($person->token());
        $this->assertNull($person->record());
        $this->assertNull($person->memberships());
        $this->assertSame([], $person->children());
        $this->assertSame([], $this->api->calls);
    }

    public function test_a_refused_token_is_the_apis_refusal_and_nothing_more_is_asked(): void
    {
        $this->api->respond('GET', '/api/v1/tokens/current', 403, ['error' => ['code' => 'permissionMissing', 'message' => 'No.', 'devMessage' => 'Not held.', 'fields' => new \stdClass]]);
        $person = $this->person(signedIn: true);

        $record = $person->record();

        $this->assertInstanceOf(Refusal::class, $record);
        $this->assertSame('permissionMissing', $record->error->code);
        $this->assertInstanceOf(Refusal::class, $person->memberships());
        $this->assertFalse($person->isGuardianOf(self::CHILD_ID));
        $this->assertCount(1, $this->api->calls);
    }

    public function test_a_record_the_client_cannot_read_is_answered_as_unexpected_and_told(): void
    {
        $this->currentToken();
        $this->api->respondOutsideTheContract('GET', '/api/v1/people/'.self::PERSON_ID, 200, ['etag' => '"r84e2980e52b2307594f8c3ae420bc3b7"', 'name' => 'No id']);
        $log = new MemoryLogger;
        $person = $this->person(signedIn: true, log: $log);

        $record = $person->record();

        $this->assertInstanceOf(Refusal::class, $record);
        $this->assertSame('unexpected', $record->error->code);
        $this->assertTrue($log->has('warning', 'The person\'s own record could not be read'));
    }

    /**
     * The reader over the scripted API.
     *
     * @param  bool  $signedIn  Whether a person is signed in.
     * @param  ?MemoryLogger  $log  Where it tells what it cannot read.
     */
    private function person(bool $signedIn, ?MemoryLogger $log = null): PortalPerson
    {
        $now = CarbonImmutable::now()->utc();
        $store = new MemorySignInStore($signedIn ? new TokenGrant('token', 'renewal', $now->getTimestamp() + 600) : null);
        $session = new SignedInSession($store, new FakeAuthorizationServer, new FixedClock($now));
        $api = new ApiClient($this->api);

        return new PortalPerson($api, new CurrentPerson($api, $session, new MemoryLogger), $session, $log ?? new MemoryLogger);
    }

    /**
     * Script the token's answer.
     */
    private function currentToken(): void
    {
        $this->api->respond('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"r7f0358a13603a169f233ccb6a8456700"',
            'person' => ['id' => self::PERSON_ID, 'etag' => '"r1a659a37eab6ba520c928881ddbc730b"', 'name' => 'Sample Person'], 'signInAddress' => null, 'grantedPermissions' => [], 'clientId' => 'ClientId', 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => CarbonImmutable::now()->utc()->addMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'signInSessionId' => 'SessionI',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesSessions' => false, 'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
    }
}
