<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AddressVoucher;
use App\Enums\CredentialType;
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
        $this->assertSame(ActorType::Person, FakeActorContext::person()->type);
        $this->assertSame('P3rsonFo', FakeActorContext::commandLine()->forPersonId);
        $this->assertSame('renewalDue', FakeActorContext::job()->cause);
    }

    public function test_a_public_call_is_the_system_with_no_credential(): void
    {
        $actor = new Actor(ActorOrigin::Request, ActorType::System, CredentialType::None, 'R3questI', cause: 'publicOperation', connectionAddress: '198.51.100.4');

        $this->assertNull($actor->personId);
    }

    /**
     * @return array<string, array{0: \Closure(): Actor, 1: string}>
     */
    public static function refusedActors(): array
    {
        return [
            'a person with no id' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Person, CredentialType::Token, 'R3questI', connectionAddress: '192.0.2.1'), 'names the person'],
            'an id that is not a public id' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Person, CredentialType::Token, 'R3questI', personId: '42', connectionAddress: '192.0.2.1'), 'public id'],
            'the command line for nobody' => [static fn (): Actor => new Actor(ActorOrigin::CommandLine, ActorType::CommandLine, CredentialType::CommandLine, null, host: 'h', systemAccount: 'a'), 'OPS-31'],
            'the command line as a person' => [static fn (): Actor => new Actor(ActorOrigin::CommandLine, ActorType::Person, CredentialType::Token, null, personId: 'P3rsonAc'), 'command line'],
            'a job as a person' => [static fn (): Actor => new Actor(ActorOrigin::Job, ActorType::Person, CredentialType::Token, null, personId: 'P3rsonAc'), 'AUD-4'],
            'the system with no cause' => [static fn (): Actor => new Actor(ActorOrigin::Job, ActorType::System, CredentialType::None, null), 'AUD-4'],
            'a request with no connection' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Person, CredentialType::Token, 'R3questI', personId: 'P3rsonAc'), 'connection'],
            'a stated address nobody vouched for' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Person, CredentialType::Token, 'R3questI', personId: 'P3rsonAc', statedAddress: '203.0.113.7', connectionAddress: '192.0.2.1'), 'SEC-54'],
            'a frontend key unnamed' => [static fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Person, CredentialType::Token, 'R3questI', personId: 'P3rsonAc', statedAddress: '203.0.113.7', connectionAddress: '192.0.2.1', addressVouchedBy: AddressVoucher::FrontendKey), 'named'],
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

    public function test_a_request_id_has_the_shape_of_a_request_id_and_not_of_a_public_id(): void
    {
        foreach ([str_repeat('a', 22), str_repeat('f', 32), 'Kq7m8sHd'] as $requestId) {
            $actor = new Actor(ActorOrigin::Request, ActorType::System, CredentialType::None, $requestId, cause: 'publicOperation', connectionAddress: '198.51.100.4');
            $this->assertSame($requestId, $actor->requestId);
        }
        $this->expectException(\InvalidArgumentException::class);
        new Actor(ActorOrigin::Request, ActorType::System, CredentialType::None, 'short1', cause: 'publicOperation', connectionAddress: '198.51.100.4');
    }
}
