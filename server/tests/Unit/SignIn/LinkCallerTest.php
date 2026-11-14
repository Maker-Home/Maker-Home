<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Contracts\SettingsReader;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Audit\Actor;
use App\Support\PublicId;
use App\Support\SettingDeclarations;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * A single-purpose link's token as the API layer holds it (docs/design.md API-19, R56): a caller that may
 * name no person, but only for a link; one that names no person is a token all the same; it is counted
 * as a source of its own; and the audit trail names it by its session and names no person.
 */
final class LinkCallerTest extends TestCase
{
    public function test_a_links_token_may_name_no_person_and_no_other_token_may(): void
    {
        $link = new Caller(CredentialKind::Link, null, $this->id(2), [TokenScope::SubscriptionsLink]);

        $this->assertTrue($link->hasToken());
        $this->assertFalse($link->isNobody());
        $this->assertSame('link:'.$this->id(2)->value, $link->logName());
        $this->assertSame('person:'.$this->id(1)->value, (new Caller(CredentialKind::Link, $this->id(1), $this->id(2), [TokenScope::PayLink]))->logName());
        foreach ([CredentialKind::Token, CredentialKind::PersonalToken, CredentialKind::HandOver] as $kind) {
            $this->assertThrows(fn (): Caller => new Caller($kind, null, $this->id(2), [TokenScope::Everything]), \InvalidArgumentException::class);
        }
        $this->assertThrows(fn (): Caller => new Caller(CredentialKind::Link, $this->id(1), null, [TokenScope::PayLink]), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Caller => new Caller(CredentialKind::Link, null, $this->id(2)), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Caller => new Caller(CredentialKind::IntegrationKey, $this->id(1), integrationKeyId: $this->id(3)), \InvalidArgumentException::class);
    }

    public function test_a_links_token_is_counted_as_itself_where_the_class_counts_tokens(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $session = $this->id(2);

        foreach ([null, $this->id(1)] as $person) {
            $this->assertSame([[CountedBy::Token, $session->value, 120]], $this->countsFor(RateLimitClass::SignedInMember, new Caller(CredentialKind::Link, $person, $session, [TokenScope::PayLink])));
        }
        $this->assertSame([[CountedBy::Address, '198.51.100.7', 120]], $this->countsFor(RateLimitClass::PublicReading, new Caller(CredentialKind::Link, null, $session, [TokenScope::PayLink])));
    }

    public function test_a_link_acting_names_its_session_and_no_person(): void
    {
        $actor = new Actor(ActorOrigin::Request, ActorKind::Link, CredentialKind::Link, 'R3questId0000000000001', connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value);
        $this->assertSame([ActorKind::Link, null, $this->id(2)->value], [$actor->kind, $actor->personId, $actor->signInSessionId]);

        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Link, CredentialKind::Link, 'R3questId0000000000001', connectionAddress: '198.51.100.4'), \InvalidArgumentException::class, 'R56');
        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Link, CredentialKind::Token, 'R3questId0000000000001', connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::Link, CredentialKind::Link, 'R3questId0000000000001', personId: $this->id(1)->value, connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorKind::IntegrationKey, CredentialKind::IntegrationKey, 'R3questId0000000000001', integrationKeyId: $this->id(3)->value, connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value), \InvalidArgumentException::class);
    }

    /**
     * What one call is counted against.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Caller  $caller  The caller.
     * @return list<array{0: CountedBy, 1: string, 2: int, 3?: string}>
     */
    private function countsFor(RateLimitClass $class, Caller $caller): array
    {
        $request = Request::create('/api/v1/anything');
        (new AddressFacts('198.51.100.7'))->keepOn($request);
        $caller->keepOn($request);

        return $this->app->make(SourceLimiter::class)->countsFor($class, $request);
    }

    /**
     * A fixed id.
     *
     * @param  int<1, 255>  $seed  Which one.
     */
    private function id(int $seed): PublicId
    {
        return PublicId::fromBits(str_repeat(chr($seed), 16));
    }
}
