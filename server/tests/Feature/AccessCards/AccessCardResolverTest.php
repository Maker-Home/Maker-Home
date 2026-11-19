<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Access\AccessCredentialType;
use App\Services\Access\CredentialResolvers;
use App\Services\AccessCards\AccessCardResolver;
use App\Services\AccessCards\AccessCards;
use App\Support\Access\ResolvedCredential;
use Illuminate\Support\Facades\DB;

/**
 * The resolver of the access card (docs/design.md ACC-6, SEC-10, LOG-3, P5): a number of a card assigned
 * at the moment asked about resolves to its person, and every other text to nobody, each by the same one
 * read, so the answer and its cost tell them apart by nothing; using a card writes nothing. It is in the
 * registry of credentials, and a card is read for its person only where the caller reads cards: a key
 * made for no hardware reads none, so there a card's number is answered as for a code nobody holds.
 */
final class AccessCardResolverTest extends AccessCardsTestCase
{
    public function test_a_card_assigned_resolves_to_its_person_and_using_it_writes_nothing(): void
    {
        $person = $this->people->person();
        $number = $this->newNumber();
        $this->cardOf($person, $number);
        $resolver = $this->app->make(AccessCardResolver::class);

        $resolved = $resolver->resolve($number, now()->toDateTimeImmutable());

        $this->assertInstanceOf(ResolvedCredential::class, $resolved);
        $this->assertSame([AccessCredentialType::AccessCard, $person->public_id, null], [$resolved->type, $resolved->personId->value, $resolved->refusal]);
        $before = (int) DB::table('audit_entries')->max('sequence');
        $used = $resolver->useOnce($resolved, now()->toDateTimeImmutable());
        $this->assertNull($used->refusal);
        $this->assertSame($before, (int) DB::table('audit_entries')->max('sequence'));
        $this->assertThrows(fn (): mixed => $resolver->useOnce(new ResolvedCredential(AccessCredentialType::PrintedCode, $person->publicId()), now()->toDateTimeImmutable()), \InvalidArgumentException::class);
    }

    public function test_text_that_is_no_card_assigned_resolves_to_nobody_each_by_the_same_one_read(): void
    {
        $working = $this->newNumber();
        $this->cardOf($this->people->person(), $working);
        $unassigned = $this->newNumber();
        $this->app->make(AccessCards::class)->unassign($this->cardOf($this->people->person(), $unassigned));
        $texts = [
            'an unassigned card' => $unassigned,
            'a card never assigned' => $this->newNumber(),
            'text of another shape' => 'not a card at all',
            'a text of 512 characters' => str_repeat('z', 512),
            'a card with its line ending' => $working."\r\n",
        ];
        $resolver = $this->app->make(AccessCardResolver::class);
        $statements = [];
        foreach (['a card assigned' => $working, ...$texts] as $what => $text) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $resolved = $resolver->resolve($text, now()->toDateTimeImmutable());
            $statements[$what] = array_map(static fn (array $query): string => (string) $query['query'], DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($what === 'a card assigned', $resolved !== null, "{$what} resolves only where it is a card assigned.");
        }

        foreach ($statements as $what => $read) {
            $this->assertSame($statements['a card assigned'], $read, "{$what} costs the one read a card assigned does.");
        }
        $this->assertCount(1, $statements['a card assigned']);
    }

    public function test_a_card_answers_for_the_moment_it_is_asked_about_and_a_card_handed_on_for_its_new_person(): void
    {
        $first = $this->people->person();
        $second = $this->people->person();
        $number = $this->newNumber();
        $this->travelTo(now()->subHours(2));
        $card = $this->cardOf($first, $number);
        $this->travelTo(now()->addHour());
        $unassigned = $this->app->make(AccessCards::class)->unassign($card);
        $this->travelBack();
        $again = $this->cardOf($second, $number);
        $resolver = $this->app->make(AccessCardResolver::class);

        $this->assertNotNull($unassigned->unassigned_at);
        $this->assertNull($resolver->resolve($number, $card->created_at->subMinute()), 'Before it was assigned, it was nobody\'s.');
        $this->assertSame($first->public_id, $resolver->resolve($number, $card->created_at->addMinute())?->personId->value, 'While it was assigned, it was its person\'s.');
        $this->assertNull($resolver->resolve($number, $unassigned->unassigned_at), 'From the moment it was unassigned, it was nobody\'s.');
        $this->assertSame($second->public_id, $resolver->resolve($number, $again->created_at->addSecond())?->personId->value, 'Assigned again, it is the new person\'s.');
    }

    public function test_an_empty_text_is_no_credential(): void
    {
        $this->assertThrows(fn (): mixed => $this->app->make(AccessCardResolver::class)->resolve('', now()->toDateTimeImmutable()), \InvalidArgumentException::class);
    }

    public function test_the_card_is_a_type_the_registry_asks_and_a_key_made_for_no_hardware_reads_no_card(): void
    {
        $member = $this->states->inGoodStanding();
        $number = $this->newNumber();
        $this->cardOf($member, $number);
        $reader = $this->reader();

        $this->assertContains(AccessCredentialType::AccessCard, $this->app->make(CredentialResolvers::class)->types());
        $this->assertSame($member->public_id, $this->app->make(CredentialResolvers::class)->resolve($number, now()->toDateTimeImmutable())?->personId->value);
        $this->assertNull($this->app->make(CredentialResolvers::class)->resolve($number, now()->toDateTimeImmutable(), AccessCredentialType::codes()));
        $this->check($number, $reader)->assertStatus(200)->assertJsonPath('allowed', false)->assertJsonPath('reason', 'credentialUnknown');
        $this->check($this->codeOf($member), $reader)->assertStatus(200)->assertJsonPath('allowed', true);
    }
}
