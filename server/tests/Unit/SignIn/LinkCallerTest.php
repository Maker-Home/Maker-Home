<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Audit\Actor;
use App\Support\PublicId;
use App\Support\SettingDeclarations;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;
use Tests\Support\Stubs\FakeSinglePurposeLinkRepository;
use Tests\TestCase;

/**
 * A single-purpose link's token as the API layer holds it (docs/design.md API-19, R56): a caller that may
 * name no person, but only for a link; one that names no person is a token all the same; every session
 * exchanged from one link is counted as one source, the link's own; and the audit trail names it by its
 * session and names no person.
 */
final class LinkCallerTest extends TestCase
{
    public function test_a_links_token_may_name_no_person_and_no_other_token_may(): void
    {
        $link = new Caller(CredentialType::Link, null, $this->id(2), [TokenScope::SubscriptionsLink]);

        $this->assertTrue($link->hasToken());
        $this->assertFalse($link->isNobody());
        $this->assertSame('link:'.$this->id(2)->value, $link->logName());
        $this->assertSame('person:'.$this->id(1)->value, (new Caller(CredentialType::Link, $this->id(1), $this->id(2), [TokenScope::PayLink]))->logName());
        foreach ([CredentialType::Token, CredentialType::PersonalToken, CredentialType::HandOver] as $type) {
            $this->assertThrows(fn (): Caller => new Caller($type, null, $this->id(2), [TokenScope::Everything]), \InvalidArgumentException::class);
        }
        $this->assertThrows(fn (): Caller => new Caller(CredentialType::Link, $this->id(1), null, [TokenScope::PayLink]), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Caller => new Caller(CredentialType::Link, null, $this->id(2)), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Caller => new Caller(CredentialType::IntegrationKey, $this->id(1), integrationKeyId: $this->id(3)), \InvalidArgumentException::class);
    }

    public function test_only_a_token_of_everything_or_a_personal_token_answers_a_signed_in_person(): void
    {
        $person = $this->id(1);

        $this->assertSame($person, (new Caller(CredentialType::Token, $person, $this->id(2), [TokenScope::Everything]))->signedInPersonId());
        $this->assertSame($person, (new Caller(CredentialType::PersonalToken, $person, $this->id(2), [TokenScope::Everything]))->signedInPersonId());
        $this->assertNull((new Caller(CredentialType::Link, $person, $this->id(2), [TokenScope::PayLink]))->signedInPersonId(), 'A link never signs its person in.');
        $this->assertNull((new Caller(CredentialType::HandOver, $person, $this->id(2), [TokenScope::HandOver]))->signedInPersonId());
        $this->assertNull((new Caller(CredentialType::Link, null, $this->id(2), [TokenScope::SubscriptionsLink]))->signedInPersonId());
        $this->assertNull((new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->id(3)))->signedInPersonId());
        $this->assertNull(Caller::nobody()->signedInPersonId());
    }

    public function test_two_sessions_of_one_link_are_counted_as_the_link_where_the_class_counts_tokens(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->swap(SettingsReader::class, new StaticSettings($values));
        $links = new FakeSinglePurposeLinkRepository;
        $link = $this->id(9);
        $links->exchanged = [$this->id(2)->value => $link, $this->id(4)->value => $link];
        $this->swap(SinglePurposeLinkRepository::class, $links);

        foreach ([[null, $this->id(2)], [$this->id(1), $this->id(4)]] as [$person, $session]) {
            $this->assertSame([[CountedBy::Token, $link->value, 120]], $this->countsFor(RateLimitClass::SignedInMember, new Caller(CredentialType::Link, $person, $session, [TokenScope::PayLink])));
        }
        $this->assertSame([[CountedBy::Token, $this->id(5)->value, 120]], $this->countsFor(RateLimitClass::SignedInMember, new Caller(CredentialType::PersonalToken, $this->id(1), $this->id(5), [TokenScope::Everything])), 'A personal token is counted as itself.');
        $this->assertSame([[CountedBy::Address, '198.51.100.7', 120]], $this->countsFor(RateLimitClass::PublicReading, new Caller(CredentialType::Link, null, $this->id(2), [TokenScope::PayLink])));
    }

    public function test_a_link_acting_names_its_session_and_no_person(): void
    {
        $actor = new Actor(ActorOrigin::Request, ActorType::Link, CredentialType::Link, 'R3questId0000000000001', connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value);
        $this->assertSame([ActorType::Link, null, $this->id(2)->value], [$actor->type, $actor->personId, $actor->signInSessionId]);

        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Link, CredentialType::Link, 'R3questId0000000000001', connectionAddress: '198.51.100.4'), \InvalidArgumentException::class, 'R56');
        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Link, CredentialType::Token, 'R3questId0000000000001', connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorType::Link, CredentialType::Link, 'R3questId0000000000001', personId: $this->id(1)->value, connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value), \InvalidArgumentException::class);
        $this->assertThrows(fn (): Actor => new Actor(ActorOrigin::Request, ActorType::IntegrationKey, CredentialType::IntegrationKey, 'R3questId0000000000001', integrationKeyId: $this->id(3)->value, connectionAddress: '198.51.100.4', signInSessionId: $this->id(2)->value), \InvalidArgumentException::class);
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
        (new AddressDetails('198.51.100.7'))->keepOn($request);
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
