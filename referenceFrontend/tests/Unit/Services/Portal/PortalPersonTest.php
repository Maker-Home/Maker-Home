<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipList;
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

final class PortalPersonTest extends TestCase
{
    private const string PERSON_ID = 'PersonId00000000000001';

    private const string CHILD_ID = 'ChildId000000000000001';

    private ScriptedApiTransport $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApiTransport;
    }

    public function test_the_record_and_the_memberships_are_read_once_for_the_tokens_person(): void
    {
        $this->currentToken();
        $this->api->answer('GET', '/api/v1/people/'.self::PERSON_ID, 200, ['id' => self::PERSON_ID, 'name' => 'Sample Member', 'guardianOf' => [['id' => self::CHILD_ID, 'name' => 'Sample Child']]]);
        $this->api->answer('GET', '/api/v1/people/'.self::PERSON_ID.'/memberships', 200, ['items' => [], 'nextCursor' => null]);
        $person = $this->person(signedIn: true);

        $record = $person->record();
        $memberships = $person->memberships();

        $this->assertInstanceOf(Person::class, $record);
        $this->assertSame($record, $person->record());
        $this->assertInstanceOf(MembershipList::class, $memberships);
        $this->assertSame($memberships, $person->memberships());
        $this->assertTrue($person->isGuardianOf(self::CHILD_ID));
        $this->assertFalse($person->isGuardianOf(self::PERSON_ID));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID));
        $this->assertSame(['limit' => (string) PortalPerson::MEMBERSHIPS_READ], $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON_ID.'/memberships')[0]['query']);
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
        $this->api->answer('GET', '/api/v1/tokens/current', 403, ['error' => ['code' => 'permissionMissing', 'message' => 'No.', 'devMessage' => 'Not held.', 'fields' => new \stdClass]]);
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
        $this->api->answerOutsideTheContract('GET', '/api/v1/people/'.self::PERSON_ID, 200, ['name' => 'No id']);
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
        $this->api->answer('GET', '/api/v1/tokens/current', 200, [
            'personId' => self::PERSON_ID, 'personName' => 'Sample Person', 'signInAddress' => null, 'permissionsHeld' => [], 'clientId' => 'ClientId00000000000001', 'personalTokenId' => null, 'scope' => 'everything',
            'issuedAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => CarbonImmutable::now()->utc()->addMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'signInSessionId' => 'SessionId0000000000001',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null,
        ]);
    }
}
