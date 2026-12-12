<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\People\PersonMerger;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\WorkingTable;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCardDigestKey;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCardResolver;
use App\Services\AccessCards\AccessCards;
use App\Services\Audit\WorkingStore;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What happens to a card beyond its operations (docs/design.md MEM-14, SEC-64): a merge moves the merged
 * person's cards to the person kept, each as it was, so a card assigned goes on resolving to the person
 * kept; and once the master key is replaced, every card is still matched and none can be assigned a second
 * time, the digest key and each number are encrypted again, and each digest stays as it was.
 */
final class AccessCardMergeAndKeysTest extends AccessCardsTestCase
{
    public function test_a_merge_moves_the_cards_to_the_person_kept_each_as_it_was(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $number = $this->newNumber();
        $assigned = $this->cardOf($merged, $number);
        $unassigned = $this->app->make(AccessCards::class)->unassign($this->cardOf($merged));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame([$kept->id, $kept->id], [$this->stored(AccessCard::class)->whereKey($assigned->id)->value('person_id'), $this->stored(AccessCard::class)->whereKey($unassigned->id)->value('person_id')]);
        $this->assertNull($this->stored(AccessCard::class)->whereKey($assigned->id)->value('unassigned_at'));
        $this->assertSame($kept->public_id, $this->app->make(AccessCardResolver::class)->resolve($number, now()->toDateTimeImmutable())?->personId->value);
    }

    public function test_after_the_master_key_is_replaced_every_card_is_matched_and_none_is_assigned_twice_and_both_stores_are_encrypted_again(): void
    {
        $random = $this->app->make(RandomSource::class);
        $processKeyring = $this->app->make(Keyring::class);
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->app->forgetInstance(AccessCardDigestKey::class);
        $digestKey = $this->app->make(AccessCardDigestKey::class)->key();
        $this->useKeyring(new Keyring($retired, [], $random));
        $keyRow = (string) DB::table('access_card_digest_keys')->where('name', AccessCardDigestKey::NAME)->value('encrypted_key');
        DB::transaction(fn (): int => $this->app->make(WorkingStore::class)->write(WorkingTable::AccessCardDigestKeys, static fn (Builder $table): int => $table->where('name', AccessCardDigestKey::NAME)->update(['encrypted_key' => (new Keyring($retired, [], $random))->encrypt(AccessCardDigestKey::purpose(), $digestKey)])));
        $holder = $this->people->person();
        $number = $this->newNumber();
        $card = $this->cardOf($holder, $number);
        $this->assertStringStartsWith('{enc:7.1}', $card->encrypted_number);
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $numbers = $this->app->make(AccessCardNumbers::class);
        $key = $this->app->make(AccessCardDigestKey::class);
        try {
            $this->assertSame($holder->public_id, $this->app->make(AccessCardResolver::class)->resolve($number, now()->toDateTimeImmutable())?->personId->value, 'Still matched before anything is encrypted again.');
            $second = $this->app->make(AccessCards::class)->assign($this->people->person(), AccessCardNumber::parse($number) ?? throw new \LogicException('A number.'), null, null, ActedBy::system());
            $this->assertSame(RefusalCode::AccessCardTaken, $second instanceof Refusal ? $second->code : null, 'No number is assigned a second time meanwhile.');
            $names = array_map(static fn (object $registered): string => $registered->name(), $this->app->make(ReencryptableStores::class)->all());
            $this->assertContains('Access card numbers', $names);
            $this->assertContains('Access card digest key', $names);
            $this->assertCount(1, $key->listUnderOldKeys());
            $this->assertTrue(DB::transaction(static fn (): bool => $key->reencrypt($key->listUnderOldKeys()[0])));
            $named = array_values(array_filter(iterator_to_array($numbers->listUnderOldKeys(), false), static fn (StoredSecret $secret): bool => $secret->id === $card->public_id));
            $this->assertCount(1, $named);
            $this->assertTrue(DB::transaction(static fn (): bool => $numbers->reencrypt($named[0])));
            $this->assertFalse(DB::transaction(static fn (): bool => $numbers->reencrypt($named[0])), 'Done once.');

            $again = $this->stored(AccessCard::class)->whereKey($card->id)->sole();
            $this->assertStringStartsWith('{enc:8.1}', $again->encrypted_number);
            $this->assertStringStartsWith('{enc:8.1}', (string) DB::table('access_card_digest_keys')->where('name', AccessCardDigestKey::NAME)->value('encrypted_key'));
            $this->assertSame([$number, $card->number_digest], [$numbers->numberOf($again)->text(), $again->number_digest], 'The digest stays as it was.');
            $this->assertSame($digestKey, $key->key());
            $this->assertSame($holder->public_id, $this->app->make(AccessCardResolver::class)->resolve($number, now()->toDateTimeImmutable())?->personId->value);
        } finally {
            DB::transaction(fn (): int => $this->app->make(WorkingStore::class)->write(WorkingTable::AccessCardDigestKeys, static fn (Builder $table): int => $table->where('name', AccessCardDigestKey::NAME)->update(['encrypted_key' => $keyRow])));
            $this->leaveUnderTheProcessKey($card, $numbers, $processKeyring);
        }
    }

    /**
     * Encrypt the card's number again under the keyring this process holds, so that no later test in the
     * process meets a card it cannot read.
     *
     * @param  AccessCard  $card  The card the test made.
     * @param  AccessCardNumbers  $numbers  The numbers under the test's keyring, which reads it.
     * @param  Keyring  $processKeyring  The keyring the process held before the test replaced it.
     */
    private function leaveUnderTheProcessKey(AccessCard $card, AccessCardNumbers $numbers, Keyring $processKeyring): void
    {
        $number = $numbers->numberOf($this->stored(AccessCard::class)->whereKey($card->id)->sole());
        $this->useKeyring($processKeyring);
        $stored = $this->stored(AccessCard::class)->whereKey($card->id)->sole();
        $stored->encrypted_number = $this->app->make(AccessCardNumbers::class)->encrypt($number);
        DB::transaction(static fn (): bool => $stored->save());
    }

    /**
     * Use a keyring from here on, made afresh by everything that holds one.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->swap(Keyring::class, $keyring);
        $this->app->forgetInstance(AccessCardDigestKey::class);
        $this->app->forgetInstance(AccessCardNumbers::class);
        $this->app->forgetInstance(AccessCards::class);
    }
}
