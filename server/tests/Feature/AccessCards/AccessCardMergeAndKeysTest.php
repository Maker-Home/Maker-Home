<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\People\PersonMerger;
use App\Contracts\RandomSource;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCardResolver;
use App\Services\AccessCards\AccessCards;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;

/**
 * What happens to a card beyond its operations (docs/design.md MEM-14, SEC-64): a merge moves the merged
 * person's cards to the person kept, each as it was, so a card assigned goes on resolving to the person
 * kept; and once the master key is replaced, encrypting a card's number again writes its digest again
 * under the current key, so a card not yet done is not matched and one done is matched again.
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

    public function test_after_the_master_key_is_replaced_encrypting_a_number_again_writes_its_digest_again(): void
    {
        $random = $this->app->make(RandomSource::class);
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->useKeyring(new Keyring($retired, [], $random));
        $number = $this->newNumber();
        $card = $this->cardOf($this->people->person(), $number);
        $this->assertStringStartsWith('{enc:7.1}', $card->encrypted_number);
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $store = $this->app->make(AccessCardNumbers::class);

        $this->assertContains('access_cards.encrypted_number', $store->reaches());
        $this->assertContains('Access card numbers', array_map(static fn (object $registered): string => $registered->name(), $this->app->make(ReencryptableStores::class)->all()));
        $this->assertNull($this->app->make(AccessCardResolver::class)->resolve($number, now()->toDateTimeImmutable()), 'Not matched under the new key until it is done.');
        $named = array_values(array_filter(iterator_to_array($store->underOldKeys(), false), static fn (StoredSecret $secret): bool => $secret->id === $card->public_id));
        $this->assertCount(1, $named);
        $this->assertTrue(DB::transaction(static fn (): bool => $store->reencrypt($named[0])));
        $this->assertFalse(DB::transaction(static fn (): bool => $store->reencrypt($named[0])), 'Done once.');

        $again = $this->stored(AccessCard::class)->whereKey($card->id)->sole();
        $this->assertStringStartsWith('{enc:8.1}', $again->encrypted_number);
        $this->assertSame($number, $store->numberOf($again)->text());
        $this->assertSame($card->public_id, $this->stored(AccessCard::class)->where('number_digest', $again->number_digest)->value('public_id'));
        $this->assertNotSame($card->number_digest, $again->number_digest);
        $this->assertNotNull($this->app->make(AccessCardResolver::class)->resolve($number, now()->toDateTimeImmutable()), 'Matched again once done.');
    }

    /**
     * Use a keyring from here on, made afresh by everything that holds one.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        $this->app->forgetInstance(AccessCardNumbers::class);
        $this->app->forgetInstance(AccessCards::class);
    }
}
