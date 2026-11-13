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
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

final class CurrentPersonTest extends TestCase
{
    public function test_nobody_signed_in_is_nobody_and_holds_nothing_and_the_api_is_not_asked(): void
    {
        $transport = new FakeApiTransport;
        $person = new CurrentPerson(new ApiClient($transport), $this->session(signedIn: false), new MemoryLogger);

        $this->assertNull($person->id());
        $this->assertSame([], $person->permissions());
        $this->assertSame([], $transport->calls);
    }

    public function test_the_persons_permissions_are_what_the_api_answers_read_once_a_request(): void
    {
        $personId = A::id('signedIn');
        $transport = new FakeApiTransport([
            [200, (string) json_encode(A::currentToken($personId, A::id('session')))],
            [200, (string) json_encode(A::list([A::personPermission('system.role.view')], 'more'))],
            [200, (string) json_encode(A::list([A::personPermission('members.signIn.own')]))],
        ]);
        $person = new CurrentPerson(new ApiClient($transport), $this->session(signedIn: true), new MemoryLogger);

        $this->assertSame($personId, $person->id());
        $this->assertSame(['system.role.view', 'members.signIn.own'], $person->permissions());
        $this->assertTrue($person->holds(PermissionKey::SystemRoleView));
        $this->assertFalse($person->holds(PermissionKey::SystemGlobalAdmin));
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/people/'.$personId.'/permissions', '/api/v1/people/'.$personId.'/permissions'], array_column($transport->calls, 'path'));
    }

    public function test_a_refusal_or_an_answer_that_cannot_be_read_holds_nothing(): void
    {
        $refused = new CurrentPerson(new ApiClient(new FakeApiTransport([[401, (string) json_encode(A::refusal('noCredential'))]])), $this->session(signedIn: true), new MemoryLogger);
        $log = new MemoryLogger;
        $unreadable = new CurrentPerson(new ApiClient(new FakeApiTransport([[200, '{"personId":7}']])), $this->session(signedIn: true), $log);

        $this->assertNull($refused->id());
        $this->assertSame([], $refused->permissions());
        $this->assertSame([], $unreadable->permissions());
        $this->assertTrue($log->has('warning', 'The token in use could not be read'));
    }

    /**
     * A browser's sign-in, with a token that is not due for renewal.
     *
     * @param  bool  $signedIn  Whether a person is signed in.
     */
    private function session(bool $signedIn): SignedInSession
    {
        $clock = new FixedClock(CarbonImmutable::parse('2030-01-15T09:30:00Z'));
        $store = new MemorySignInStore;
        if ($signedIn) {
            $store->signIn(new TokenGrant('access', 'refresh', $clock->now()->getTimestamp() + 600));
        }

        return new SignedInSession($store, new FakeAuthorizationServer, $clock);
    }
}
