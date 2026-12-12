<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Purchases\PurchaseState;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\Purchases;
use App\Support\Joining\JoiningSettings;
use App\Support\People\NewPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * Who lets an earlier joining go (docs/design.md MEM-4, SEC-13): only a caller who proves its secret, or
 * its buyer signed in, so a stranger who types an owner's address stops none of the owner's joinings; an
 * earlier joining named that does not exist is written as a refused credential and counted once, as a
 * failure of the class; and
 * a person on record whose record holds no date of birth gives one as they join (AGE-1).
 */
final class JoinReplacingTest extends JoiningTestCase
{
    use GuessesCountedOnce;

    public function test_an_earlier_joining_named_that_does_not_exist_is_written_once_and_counted_once_as_a_failure(): void
    {
        $plan = $this->fixture->plan();
        [$firstId, $firstSecret] = $this->joined($plan, $this->visitor());
        $guessed = 'AGuessedSecretOfAnEarlierJoining';
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting, [JoiningSettings::PURCHASES_PER_MINUTE => 100]);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->join($plan, $this->visitor(['replacementFor' => ['purchaseId' => $this->unknownId()->value, 'secret' => $guessed]])),
            [404, 'notFound'],
            fn (): TestResponse => $this->join($plan, $this->visitor(['replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]])),
            201,
            $guessed,
            fn (): int => $this->stored(Purchase::class)->count(),
        );
    }

    public function test_strangers_who_type_an_owners_address_leave_the_owners_joining_open_and_the_owner_goes_on(): void
    {
        $plan = $this->fixture->plan();
        $owner = $this->visitor();
        [$ownersId, $ownersSecret] = $this->joined($plan, $owner);
        $this->signAll($ownersId, $ownersSecret);
        $this->checkout($ownersId, $ownersSecret)->assertStatus(201);

        foreach (range(1, 3) as $stranger) {
            $this->travel(1)->minutes();
            $this->joined($plan, $this->visitor(['email' => $owner['email'], 'legalName' => 'Sample Stranger']));
        }

        $this->assertSame(PurchaseState::Open, $this->stateOf($ownersId), 'A joining typed with the address cancels none of its owner\'s.');
        $this->travel(1)->minutes();
        $this->joined($plan, $owner);
    }

    public function test_a_visitor_who_goes_back_replaces_their_own_joining_by_its_secret_and_only_by_it(): void
    {
        $plan = $this->fixture->plan();
        $body = $this->visitor();
        [$firstId, $firstSecret] = $this->joined($plan, $body);

        $unknown = $this->join($plan, $this->visitor(['email' => $body['email'], 'replacementFor' => ['purchaseId' => $this->unknownId()->value, 'secret' => $firstSecret]]))->assertStatus(404);
        $wrong = $this->join($plan, $this->visitor(['email' => $body['email'], 'replacementFor' => ['purchaseId' => $firstId, 'secret' => 'not-'.$firstSecret]]))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->json('error'), $wrong->json('error'), 'A wrong secret is answered as a purchase that does not exist.');
        $this->assertSame(PurchaseState::Open, $this->stateOf($firstId));

        $this->travel(1)->minutes();
        $this->join($this->fixture->plan(), $this->visitor(['replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]]))->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['replacementFor.purchaseId' => 'That purchase is not of this plan, so it is not replaced.']);
        $this->join($plan, $this->visitor(['dateOfBirth' => $this->people->bornYearsAgo(15)->format('Y-m-d'), 'replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]]))->assertStatus(422)
            ->assertJsonPath('error.code', 'guardianNeeded');
        $this->assertSame(PurchaseState::Open, $this->stateOf($firstId), 'Where the new joining is refused, the earlier one stays open.');

        $this->travel(1)->minutes();
        [$secondId] = $this->joined($plan, $this->visitor(['email' => $body['email'], 'replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]]));

        $this->assertSame(PurchaseState::Canceled, $this->stateOf($firstId), 'The secret\'s holder replaced it.');
        $this->assertTrue(TableText::anyHolds(['audit_entries'], $firstId), 'The search looks where the replacing is recorded.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs', 'hook_outbox'], $firstSecret), 'The secret sent is kept nowhere.');
        $this->assertSame(PurchaseState::Open, $this->stateOf($secondId));
        $this->join($plan, ['replacementFor' => ['purchaseId' => $firstId]])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_an_earlier_joining_whose_payment_is_going_through_is_not_replaced(): void
    {
        $plan = $this->fixture->plan();
        [$firstId, $firstSecret] = $this->joined($plan, $this->visitor());
        $this->signAll($firstId, $firstSecret);
        $begun = $this->checkout($firstId, $firstSecret)->assertStatus(201);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

        $this->join($plan, $this->visitor(['replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]]))->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertSame(PurchaseState::Open, $this->stateOf($firstId));
    }

    public function test_a_buyer_signed_in_who_starts_again_lets_their_own_earlier_joining_go(): void
    {
        [, $headers] = $this->signedIn();
        $plan = $this->fixture->plan();
        [$firstId] = $this->joined($plan, [], $headers);

        $this->join($plan, ['replacementFor' => ['purchaseId' => $firstId, 'secret' => 'anything']], $headers)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        [$secondId] = $this->joined($plan, [], $headers);

        $this->assertSame(PurchaseState::Canceled, $this->stateOf($firstId));
        $this->assertSame(PurchaseState::Open, $this->stateOf($secondId));
    }

    public function test_a_person_on_record_with_no_date_of_birth_gives_one_and_it_is_written_once_paid(): void
    {
        $records = $this->app->make(PersonRepository::class);
        $unborn = DB::transaction(static fn (): Person => $records->create(new NewPerson('Sample Undated', email: 'undated-'.bin2hex(random_bytes(5)).'@example.org')));
        [, $headers] = $this->signedIn(person: $unborn);
        [, $datedHeaders] = $this->signedIn();
        $plan = $this->fixture->plan();

        $this->join($plan, [], $headers)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['dateOfBirth' => 'Give your date of birth to join.']);
        $this->join($plan, ['dateOfBirth' => $this->people->bornYearsAgo(17)->format('Y-m-d')], $headers)->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->join($plan, ['dateOfBirth' => $this->people->bornYearsAgo(40)->format('Y-m-d')], $datedHeaders)->assertStatus(400)
            ->assertJsonPath('error.fields', ['dateOfBirth' => 'Your date of birth is on your record already, so it is not sent.']);
        $this->travel(1)->minutes();
        $this->join($plan, ['dateOfBirth' => $this->people->bornYearsAgo(40)->format('Y-m-d'), 'legalName' => 'Someone Else'], $headers)->assertStatus(400)->assertJsonPath('error.fields', ['legalName' => 'A person on record joins as themselves and sends nothing.']);
        $born = $this->people->bornYearsAgo(40)->format('Y-m-d');
        [$purchaseId, $secret] = $this->joined($plan, ['dateOfBirth' => $born], $headers);
        $this->assertNull($this->stored(Person::class)->whereKey($unborn->id)->value('date_of_birth'), 'Nothing is written before the payment.');
        $this->callOperation('POST', '/api/v1/people/'.$unborn->public_id.'/agreementSignatures', ['documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $unborn->display_name], $headers)->assertStatus(201);
        $this->payFor($purchaseId, $secret);

        $this->assertSame($born, $this->stored(Person::class)->whereKey($unborn->id)->value('date_of_birth'), 'Once paid, the date of birth given is on the record.');
    }

    /**
     * Where a purchase stands now.
     *
     * @param  string  $purchaseId  Its public id.
     */
    private function stateOf(string $purchaseId): PurchaseState
    {
        return $this->app->make(Purchases::class)->stateOf($this->purchase($purchaseId));
    }
}
