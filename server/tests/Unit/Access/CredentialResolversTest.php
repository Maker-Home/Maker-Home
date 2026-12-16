<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Services\Access\CredentialResolvers;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;
use App\Support\PublicId;
use Tests\Support\Access\FakeCredentialResolver;
use Tests\TestCase;

/**
 * The registry of types of credential (docs/design.md ACC-4, ACC-24, SEC-10, LOG-3): it answers nobody while it
 * is empty, asks every resolver every time and answers the first that found a person among the types the
 * caller reads, a credential of another type being nobody's though its resolver is still asked, makes a resolver
 * once and only when a credential is first resolved, refuses a type added twice and a text that is
 * empty, and leaves the text shown out of every exception's trace. The container gives one per process.
 */
final class CredentialResolversTest extends TestCase
{
    /** A code's text, which nothing here keeps. */
    private const string TEXT = 'SampleTextOfACodeThatNothingHereKeeps000000';

    private \DateTimeImmutable $at;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->at = new \DateTimeImmutable('@1000000000');
    }

    public function test_it_answers_nobody_while_no_resolver_is_added(): void
    {
        $registry = new CredentialResolvers;

        $this->assertSame([], $registry->types());
        $this->assertNull($registry->resolve(self::TEXT, $this->at));
    }

    public function test_it_answers_whose_a_text_is_with_the_type_of_its_resolver(): void
    {
        $person = $this->personId("\x01");
        $fake = new FakeCredentialResolver;
        $fake->holds(self::TEXT, $person);
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => $fake);

        $resolved = $registry->resolve(self::TEXT, $this->at);

        $this->assertInstanceOf(ResolvedCredential::class, $resolved);
        $this->assertSame(AccessCredentialType::Badge, $resolved->type);
        $this->assertSame($person->value, $resolved->personId->value);
        $this->assertNull($registry->resolve(self::TEXT.'x', $this->at), 'A text that only begins as a held one is nobody\'s.');
        $this->assertNull($registry->resolve('not a code at all', $this->at));
        $this->assertSame([AccessCredentialType::Badge], $registry->types());
    }

    public function test_it_asks_every_resolver_every_time_whether_or_not_the_text_is_somebodys(): void
    {
        $fake = new FakeCredentialResolver;
        $fake->holds(self::TEXT, $this->personId("\x02"));
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => $fake);

        $this->assertNotNull($registry->resolve(self::TEXT, $this->at));
        $this->assertNull($registry->resolve('nobody\'s', $this->at));
        $this->assertNotNull($registry->resolve(self::TEXT, $this->at));

        $this->assertSame(3, $fake->timesAsked(), 'Asked for somebody\'s text and for nobody\'s alike, and again each time.');
    }

    public function test_only_the_types_read_are_answered_and_the_resolvers_of_the_others_are_still_asked(): void
    {
        $codeHolder = $this->personId("\x03");
        $cardHolder = $this->personId("\x04");
        $codes = new FakeCredentialResolver;
        $codes->holds(self::TEXT, $codeHolder);
        $cards = new FakeCredentialResolver(AccessCredentialType::AccessCard);
        $cards->holds(self::TEXT, $cardHolder);
        $cards->holds('0004213377', $cardHolder);
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::AccessCard, static fn (): CredentialResolver => $cards);
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => $codes);

        $this->assertSame($codeHolder->value, $registry->resolve(self::TEXT, $this->at)?->personId->value, 'Every type read: the first in the order of the cases.');
        $this->assertSame($codeHolder->value, $registry->resolve(self::TEXT, $this->at, AccessCredentialType::cases())?->personId->value);
        $this->assertSame($cardHolder->value, $registry->resolve(self::TEXT, $this->at, [AccessCredentialType::AccessCard])?->personId->value, 'The first among the types read.');
        $this->assertNull($registry->resolve('0004213377', $this->at, AccessCredentialType::codes()), 'A card where only codes are read is nobody\'s.');
        $this->assertNull($registry->resolve(self::TEXT, $this->at, [AccessCredentialType::SessionPass]), 'Somebody\'s of a type not read is nobody\'s.');
        $this->assertNull($registry->resolve(self::TEXT, $this->at, []), 'Nothing read, nobody\'s.');
        $this->assertSame([6, 6], [$codes->timesAsked(), $cards->timesAsked()], 'Both resolvers were asked every time, whichever types were read.');
    }

    public function test_the_codes_are_every_type_but_the_access_card_in_the_order_of_the_cases(): void
    {
        $this->assertSame([AccessCredentialType::Badge, AccessCredentialType::SessionPass], AccessCredentialType::codes());
        $this->assertSame([AccessCredentialType::Badge, AccessCredentialType::AccessCard], AccessCredentialType::inOrder([AccessCredentialType::AccessCard, AccessCredentialType::Badge, AccessCredentialType::AccessCard]));
    }

    public function test_a_resolver_is_made_the_first_time_a_text_is_resolved_and_only_once(): void
    {
        $made = 0;
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static function () use (&$made): CredentialResolver {
            $made++;

            return new FakeCredentialResolver;
        });
        $this->assertSame(0, $made, 'Adding a type builds nothing.');

        $registry->resolve(self::TEXT, $this->at);
        $registry->resolve(self::TEXT, $this->at);

        $this->assertSame(1, $made);
    }

    public function test_a_type_added_twice_is_refused(): void
    {
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => new FakeCredentialResolver);

        $this->expectException(\LogicException::class);
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => new FakeCredentialResolver);
    }

    public function test_no_text_is_refused_before_any_resolver_is_asked(): void
    {
        $fake = new FakeCredentialResolver;
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => $fake);

        try {
            $registry->resolve('', $this->at);
            $this->fail('An empty text is no credential.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, $fake->timesAsked());
        }
        $this->expectException(\InvalidArgumentException::class);
        (new CredentialResolvers)->resolve('', $this->at);
    }

    public function test_the_text_shown_is_in_no_trace_of_an_exception_a_resolver_throws(): void
    {
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => new class implements CredentialResolver
        {
            /**
             * Fails as a resolver whose database is gone would.
             *
             * @param  string  $presented  What was shown.
             * @param  \DateTimeImmutable  $at  The moment.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
            {
                throw new \RuntimeException('The store of codes cannot be reached.');
            }

            /**
             * Fails the same way.
             *
             * @param  ResolvedCredential  $credential  The credential.
             * @param  \DateTimeImmutable  $at  The moment.
             * @param  bool  $tellsNotice  Whether a notice is told now, which it never reaches.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
            {
                throw new \RuntimeException('The store of codes cannot be reached.');
            }
        });

        try {
            $registry->resolve(self::TEXT, $this->at);
            $this->fail('The resolver\'s fault reaches the caller.');
        } catch (\RuntimeException $fault) {
            $this->assertStringNotContainsString(self::TEXT, $fault->getMessage());
            $this->assertStringNotContainsString(self::TEXT, $fault->getTraceAsString());
            $this->assertStringNotContainsString(self::TEXT, print_r($fault->getTrace(), true));
        }
    }

    public function test_the_container_gives_one_registry_per_process(): void
    {
        $first = $this->app->make(CredentialResolvers::class);

        $this->assertSame($first, $this->app->make(CredentialResolvers::class));
        $this->assertSame(
            AccessCredentialType::cases(),
            $this->app->make(CredentialResolvers::class)->types(),
            'What the parts added at boot is kept, a type for every case.',
        );
        $this->assertSame(['badge', 'sessionPass', 'accessCard'], array_map(static fn (AccessCredentialType $type): string => $type->value, $this->app->make(CredentialResolvers::class)->types()), 'A reader recognizes three types of credential and no other.');

        $this->expectException(\LogicException::class);
        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::Badge, static fn (): CredentialResolver => new FakeCredentialResolver);
    }

    /**
     * A person's id, made from one byte repeated.
     *
     * @param  string  $byte  The byte.
     */
    private function personId(string $byte): PublicId
    {
        return PublicId::fromBytes(str_repeat($byte, 16));
    }
}
