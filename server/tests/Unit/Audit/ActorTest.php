<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\AddressVoucher;
use App\Enums\CredentialKind;
use App\Support\Audit\Actor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeActorContext;

/**
 * An actor carries the facts the trail must answer for, and no combination it could not answer for.
 */
final class ActorTest extends TestCase
{
    public function test_the_production_shaped_actors_are_accepted(): void
    {
        $this->assertSame(ActorKind::Person, FakeActorContext::person()->kind);
        $this->assertSame('P3rsonFor000000000001a', FakeActorContext::commandLine()->forPersonId);
        $this->assertSame('renewalDue', FakeActorContext::job()->cause);
    }

    public function test_a_public_call_is_the_system_with_no_credential(): void
    {
        $actor = new Actor(ActorOrigin::Request, ActorKind::System, CredentialKind::None, 'R3questId0000000000001', cause: 'publicOperation', connectionAddress: '198.51.100.4');

        $this->assertNull($actor->personId);
    }

    /**
     * @return array<string, array{0: \Closure(): Actor, 1: string}>
     */
    public static function refusedActors(): array
    {
        return [
            'a person with no id' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Person, CredentialKind::Token, 'R3questId0000000000001', connectionAddress: '192.0.2.1'), 'names the person'],
            'an id that is not a public id' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Person, CredentialKind::Token, 'R3questId0000000000001', personId: '42', connectionAddress: '192.0.2.1'), 'public id'],
            'the command line for nobody' => [static fn (): Actor => new Actor(ActorOrigin::CommandLine, ActorKind::CommandLine, CredentialKind::CommandLine, null, host: 'h', systemAccount: 'a'), 'OPS-31'],
            'the command line as a person' => [static fn (): Actor => new Actor(ActorOrigin::CommandLine, ActorKind::Person, CredentialKind::Token, null, personId: 'P3rsonActing000000000a'), 'command line'],
            'a job as a person' => [static fn (): Actor => new Actor(ActorOrigin::Job, ActorKind::Person, CredentialKind::Token, null, personId: 'P3rsonActing000000000a'), 'AUD-4'],
            'the system with no cause' => [static fn (): Actor => new Actor(ActorOrigin::Job, ActorKind::System, CredentialKind::None, null), 'AUD-4'],
            'a request with no connection' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Person, CredentialKind::Token, 'R3questId0000000000001', personId: 'P3rsonActing000000000a'), 'connection'],
            'a stated address nobody vouched for' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Person, CredentialKind::Token, 'R3questId0000000000001', personId: 'P3rsonActing000000000a', statedAddress: '203.0.113.7', connectionAddress: '192.0.2.1'), 'SEC-54'],
            'a frontend key unnamed' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Person, CredentialKind::Token, 'R3questId0000000000001', personId: 'P3rsonActing000000000a', statedAddress: '203.0.113.7', connectionAddress: '192.0.2.1', addressVouchedBy: AddressVoucher::FrontendKey), 'named'],
        ];
    }

    /**
     * @param  \Closure(): Actor  $make
     */
    #[DataProvider('refusedActors')]
    public function test_an_actor_the_trail_could_not_answer_for_is_refused(\Closure $make, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        $make();
    }
}
