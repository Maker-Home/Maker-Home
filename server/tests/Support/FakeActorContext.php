<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\AddressVoucher;
use App\Enums\CredentialKind;
use App\Support\Audit\Actor;
use Closure;

/**
 * The actor context for tests: set by the test, and it keeps every actor it was given, in order.
 *
 * The named makers give production-shaped actors: a person through a token from a frontend that stated
 * the address, the command line for a person, and a job.
 */
final class FakeActorContext implements ActorContext
{
    /** @var list<Actor> Every actor set, in order. */
    public array $history = [];

    /**
     * @param  ?Actor  $actor  Who is acting at the start; nobody when null.
     */
    public function __construct(private ?Actor $actor = null) {}

    /**
     * A person signed in through the reference frontend, with a full-scope token.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $requestId  The request id.
     */
    public static function person(string $personId = 'P3rsonActing000000000a', string $requestId = 'R3questId0000000000001'): Actor
    {
        return new Actor(
            origin: ActorOrigin::Request,
            kind: ActorKind::Person,
            credentialKind: CredentialKind::Token,
            requestId: $requestId,
            personId: $personId,
            scope: 'everything',
            operationId: 'changeThing',
            statedAddress: '203.0.113.7',
            connectionAddress: '192.0.2.1',
            addressVouchedBy: AddressVoucher::FrontendKey,
            vouchingIntegrationKeyId: 'FrontendKey00000000001',
        );
    }

    /**
     * A write from the command line, for a person.
     *
     * @param  string  $forPersonId  The person it is made for.
     */
    public static function commandLine(string $forPersonId = 'P3rsonFor000000000001a'): Actor
    {
        return new Actor(
            origin: ActorOrigin::CommandLine,
            kind: ActorKind::CommandLine,
            credentialKind: CredentialKind::CommandLine,
            requestId: 'R3questCommand0000001a',
            forPersonId: $forPersonId,
            host: 'server-host',
            systemAccount: 'operator',
        );
    }

    /**
     * A job the system ran by itself.
     *
     * @param  string  $cause  What caused it.
     */
    public static function job(string $cause = 'renewalDue'): Actor
    {
        return new Actor(
            origin: ActorOrigin::Job,
            kind: ActorKind::System,
            credentialKind: CredentialKind::None,
            requestId: null,
            cause: $cause,
        );
    }

    /**
     * The actor now.
     */
    #[\Override]
    public function current(): ?Actor
    {
        return $this->actor;
    }

    /**
     * Set the actor, and keep it in the history.
     *
     * @param  Actor  $actor  Who is acting.
     */
    #[\Override]
    public function actAs(Actor $actor): void
    {
        $this->actor = $actor;
        $this->history[] = $actor;
    }

    /**
     * Set nobody.
     */
    #[\Override]
    public function forget(): void
    {
        $this->actor = null;
    }

    /**
     * Run some work as one actor, then put back whoever was set before.
     *
     * @template TResult
     *
     * @param  Actor  $actor  Who is acting.
     * @param  Closure(): TResult  $work  The work.
     * @return TResult
     */
    #[\Override]
    public function actingAs(Actor $actor, Closure $work): mixed
    {
        $before = $this->actor;
        $this->actAs($actor);
        try {
            return $work();
        } finally {
            $this->actor = $before;
        }
    }
}
