<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Jobs\Ledger\SendLedgerNotice;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Billing\BillingSchedule;
use App\Services\Items\DonationReceipts;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItemStopSentences;
use App\Services\Ledger\LedgerNotices;
use App\Services\SignInPages\Passwords;
use App\Support\Notifications\NotificationTarget;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\SecondFactorPagesFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Purchases\ShownPurchaseTotal;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * A visitor's recurring purchase is stopped signed in (docs/design.md SVC-2, PAY-18, MEM-4, SEC-14): a
 * visitor who buys at a recurring price, a donation or any other item, is given the email they typed as
 * their first sign-in address and is sent the set-up link once, when the first payment is confirmed, and
 * never again for a later payment; a person who signs in already and a gift given once are sent none. A
 * visitor's recurring price with an address on file is refused, to sign in first, as joining refuses it,
 * written and counted once as a failure, at the start and again at its checkout; of two such purchases of
 * one new address paid at once, the second is refused while the first's charge is under way and is
 * charged nothing; a price paid once is answered as any other. Where another record took the address while
 * the charge was out, no link is sent. Each receipt of a recurring item, a donation's own and the payment's
 * receipt of any other, first and renewal alike, and the notice of a recurring item taken, says how it is
 * stopped, true for the person: by signing in at the Store's address, with, while they have not set up
 * their sign-in, that a separate email lets them do so or, once that link has run out, how to have a new
 * one sent; and by asking the organization where they have no sign-in. None carries a link. The type of
 * link and the scope that once stopped a donation are no longer known.
 */
final class RecurringDonorSignInTest extends ItemPurchasesTestCase
{
    use GuessesCountedOnce;

    /** The last job looked at by {@see setUpLinksRun()}. */
    private int $lastJob = 0;

    /** The last job on the list before the test began, so a test runs only its own notices. */
    private int $firstJob = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->lastJob = (int) DB::table('jobs')->max('id');
        $this->firstJob = $this->lastJob;
    }

    public function test_a_visitor_who_gives_monthly_is_sent_the_set_up_link_once_and_each_receipt_says_how_to_stop_it(): void
    {
        $links = DB::table('single_purpose_links')->count();
        $donation = $this->items->donation(once: null, monthly: 900);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]);
        [$purchaseId, $secret] = $this->bought($donation, $body);
        $this->payFor($purchaseId, $secret);
        $person = $this->stored(Person::class)->whereKey($this->purchase($purchaseId)->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);

        $signIn = $this->app->make(SignInAddressRepository::class)->findForPerson($person);
        $this->assertSame(mb_strtolower((string) $body['email']), mb_strtolower((string) $signIn?->value), 'The email typed is their first sign-in address.');
        $this->assertNull($signIn?->confirmed_at, 'Nobody has confirmed it yet.');
        $this->assertSame([$person->public_id], $this->setUpLinksRun(), 'The set-up link is sent once.');
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === SignInPagesNotices::SET_UP_LINK));
        $this->assertCount(1, $sent);
        $setUpLink = (string) ($sent[0]['target']->secrets['link'] ?? '');
        $this->assertNotSame('', $setUpLink);
        $this->assertFalse(TableText::anyHolds(['jobs'], $setUpLink), 'The link is made in the worker, never on the job queue.');

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $words = DonationReceipts::STOP_WORDS['monthly'].' by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'. '.RecurringItemStopSentences::SET_UP_WORDS;
        $this->assertSame($words, $receipts[0]->parameters[DonationReceipts::STOP]);
        $this->assertSame([], $receipts[0]->secrets, 'The receipt carries no link.');
        $this->assertStringNotContainsString($setUpLink, implode(' ', $receipts[0]->parameters));
        $this->assertSame($links, DB::table('single_purpose_links')->count(), 'No single-purpose link is made for the donation.');

        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $person->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $next = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->nextDueOn();
        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($person, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();

        $again = $this->runReceipts();
        $this->assertCount(1, $again, 'The second month is paid, with its receipt.');
        $ranOut = DonationReceipts::STOP_WORDS['monthly'].' by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'. '.RecurringItemStopSentences::NEW_LINK_WORDS;
        $this->assertSame($ranOut, $again[0]->parameters[DonationReceipts::STOP], 'Once the set-up link has run out, the receipt says how to have a new one sent.');
        $this->assertSame([], $this->setUpLinksRun(), 'A second payment sends no second set-up link.');

        [, $as] = $this->signedIn(person: $person);
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/end', headers: $as)->assertStatus(200)->assertJsonPath('state', 'ended');
    }

    public function test_a_person_who_signs_in_and_gives_monthly_is_sent_no_set_up_link_and_the_receipt_says_to_sign_in(): void
    {
        $donation = $this->items->donation(once: null, monthly: 400);
        $person = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $person);
        [$purchaseId, $secret] = $this->bought($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)], $as);
        $this->payFor($purchaseId, $secret);

        $this->assertSame([], $this->setUpLinksRun());
        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $this->assertSame(DonationReceipts::STOP_WORDS['monthly'].' by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'.', $receipts[0]->parameters[DonationReceipts::STOP]);
    }

    public function test_a_person_with_a_password_whose_sign_in_address_is_not_confirmed_is_not_told_to_set_up_their_sign_in(): void
    {
        $donation = $this->items->donation(once: null, monthly: 400);
        $person = $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, 'a password chosen long ago');
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_sign_in', true)->firstOrFail();
            $point->confirmed_at = null;
            $point->save();

            return true;
        }));
        [, $as] = $this->signedIn(person: $person);
        [$purchaseId, $secret] = $this->bought($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)], $as);
        $this->payFor($purchaseId, $secret);

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $this->assertSame(DonationReceipts::STOP_WORDS['monthly'].' by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'.', $receipts[0]->parameters[DonationReceipts::STOP], 'A person who signs in with a password is told only to sign in.');
    }

    public function test_a_person_with_a_second_factor_and_no_password_whose_sign_in_address_is_not_confirmed_is_not_told_to_set_up_their_sign_in(): void
    {
        $donation = $this->items->donation(once: null, monthly: 400);
        $person = $this->people->withSignIn();
        $this->app->make(SecondFactorPagesFixture::class)->authenticatorFor($person);
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_sign_in', true)->firstOrFail();
            $point->confirmed_at = null;
            $point->save();

            return true;
        }));
        $this->assertFalse($this->app->make(Passwords::class)->has($person));
        [, $as] = $this->signedIn(person: $person);
        [$purchaseId, $secret] = $this->bought($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)], $as);
        $this->payFor($purchaseId, $secret);

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $this->assertSame(DonationReceipts::STOP_WORDS['monthly'].' by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'.', $receipts[0]->parameters[DonationReceipts::STOP], 'A person who has set up a second factor is told only to sign in.');
    }

    public function test_a_visitor_who_gives_once_is_given_no_sign_in_and_sent_no_set_up_link(): void
    {
        $donation = $this->items->donation(once: 500, monthly: null);
        [$purchaseId, $secret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]));
        $this->payFor($purchaseId, $secret);
        $person = $this->stored(Person::class)->whereKey($this->purchase($purchaseId)->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);

        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($person));
        $this->assertSame([], $this->setUpLinksRun());
        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $this->assertSame('', $receipts[0]->parameters[DonationReceipts::STOP], 'A gift given once says nothing of stopping it.');
    }

    public function test_a_visitor_s_recurring_price_with_an_address_on_file_is_refused_to_sign_in_first_and_counted_once_as_a_failure(): void
    {
        $member = $this->people->withSignIn();
        $onFile = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($member)?->value;
        $donation = $this->items->donation(once: null, monthly: 600);
        $price = $this->priceId($donation, ItemPriceTerm::Monthly);

        $this->buy($donation, $this->visitor(['itemPriceId' => $price, 'email' => strtoupper($onFile)]))->assertStatus(409)->assertJsonPath('error.code', 'accountExists')
            ->assertJsonPath('error.message', 'An account with this email address exists already. Sign in, with your password or a link sent to that address, and continue as yourself.');

        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);
        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->buy($donation, $this->visitor(['itemPriceId' => $price, 'email' => $onFile])),
            [409, 'accountExists'],
            fn (): TestResponse => $this->buy($donation, $this->visitor(['itemPriceId' => $price])),
            201,
            $onFile,
            fn (): int => $this->stored(Purchase::class)->count(),
        );
    }

    public function test_a_visitor_s_price_paid_once_with_an_address_on_file_is_answered_as_any_other(): void
    {
        $onFile = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($this->people->withSignIn())?->value;
        $donation = $this->items->donation(once: 500, monthly: null);
        $price = $this->priceId($donation, ItemPriceTerm::Once);

        $known = $this->buy($donation, $this->visitor(['itemPriceId' => $price, 'email' => $onFile]))->assertStatus(201);
        $unknown = $this->buy($donation, $this->visitor(['itemPriceId' => $price]))->assertStatus(201);

        $this->assertSame(array_keys((array) $unknown->json()), array_keys((array) $known->json()), 'Nothing tells that the address is on file.');
        $this->assertSame($unknown->json('purchase.price'), $known->json('purchase.price'));
    }

    public function test_a_visitor_who_buys_a_recurring_item_that_is_no_donation_is_sent_the_set_up_link_once_and_told_how_to_stop_it(): void
    {
        $tote = $this->items->item(monthly: 600, numbered: false, takenBy: ItemTakenBy::Anyone);
        [$purchaseId, $secret] = $this->bought($tote, $this->visitor(['itemPriceId' => $this->priceId($tote, ItemPriceTerm::Yearly)]));
        $this->payFor($purchaseId, $secret);
        $person = $this->stored(Person::class)->whereKey($this->purchase($purchaseId)->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);

        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($person)?->confirmed_at);
        $this->assertNotNull($this->app->make(SignInAddressRepository::class)->findForPerson($person), 'The email typed is their first sign-in address.');
        $this->assertSame([$person->public_id], $this->setUpLinksRun(), 'The set-up link is sent once.');
        $this->assertSame([], $this->runReceipts(), 'It is no donation.');
        $taken = $this->itemNoticesRun();
        $this->assertCount(1, $taken);
        $this->assertSame(RecurringItemNotices::STOP_LEAD.' by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'. '.RecurringItemStopSentences::SET_UP_WORDS, $taken[0]->parameters[RecurringItemNotices::STOP]);
        $this->assertSame([], $this->setUpLinksRun(), 'Nothing more is sent.');
    }

    public function test_two_monthly_gifts_of_one_new_address_paid_at_once_charge_the_first_alone_and_refuse_the_second_until_it_signs_in(): void
    {
        $donation = $this->items->donation(once: null, monthly: 700);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]);
        [$first, $firstSecret] = $this->bought($donation, $body);
        [$second, $secondSecret] = $this->bought($donation, $body);
        $firstBegun = $this->begin($first, $firstSecret)->assertStatus(201);
        $secondBegun = $this->begin($second, $secondSecret)->assertStatus(201);
        $charges = $this->stored(Charge::class)->count();

        $this->complete((string) $firstBegun->json('checkout.id'), (string) $firstBegun->json('secret'))->assertStatus(202);
        $this->complete((string) $secondBegun->json('checkout.id'), (string) $secondBegun->json('secret'))->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->assertSame($charges + 1, $this->stored(Charge::class)->count(), 'Only the first is charged.');
        $this->work();

        $this->assertNotNull($this->purchase($first)->completed_at);
        $this->assertNull($this->purchase($second)->buyer_person_id, 'Nobody is made for the second.');
        $this->begin($second, $secondSecret)->assertStatus(409)->assertJsonPath('error.code', 'accountExists');
        $this->assertSame($charges + 1, $this->stored(Charge::class)->count(), 'Nothing is charged for the second.');
    }

    public function test_a_monthly_gift_started_before_its_address_came_on_file_is_refused_at_its_checkout_and_charged_nothing(): void
    {
        $donation = $this->items->donation(once: null, monthly: 500);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]);
        [$purchaseId, $secret] = $this->bought($donation, $body);
        $this->givenSignIn((string) $body['email']);
        $charges = $this->stored(Charge::class)->count();

        $this->begin($purchaseId, $secret)->assertStatus(409)->assertJsonPath('error.code', 'accountExists');

        $this->assertSame($charges, $this->stored(Charge::class)->count());
        $this->assertNull($this->purchase($purchaseId)->buyer_person_id);
    }

    public function test_a_giver_whose_address_another_record_took_while_the_charge_was_out_is_sent_no_link_and_told_to_ask_to_stop_it(): void
    {
        $donation = $this->items->donation(once: null, monthly: 800);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]);
        [$purchaseId, $secret] = $this->bought($donation, $body);
        $begun = $this->begin($purchaseId, $secret)->assertStatus(201);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        $this->givenSignIn((string) $body['email']);
        $this->work();

        $person = $this->stored(Person::class)->whereKey($this->purchase($purchaseId)->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($person), 'The address signs the other record in.');
        $this->assertSame([], $this->setUpLinksRun(), 'No set-up link is sent.');
        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $organization = $this->app->make(SettingsReader::class)->text(SystemSettings::ORGANIZATION_NAME);
        $this->assertSame(DonationReceipts::STOP_WORDS['monthly'].' by asking '.$organization.'.', $receipts[0]->parameters[DonationReceipts::STOP], 'Signing in stops nothing for them.');
    }

    public function test_every_receipt_of_a_recurring_item_that_is_no_donation_says_how_to_stop_it_its_renewals_too(): void
    {
        $tote = $this->items->item(monthly: 600, numbered: false, takenBy: ItemTakenBy::Anyone);
        $person = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $person);
        [$purchaseId, $secret] = $this->bought($tote, ['itemPriceId' => $this->priceId($tote, ItemPriceTerm::Yearly)], $as);
        $this->payFor($purchaseId, $secret);
        $words = 'You can stop your '.$tote->name.' at any time by signing in at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'.';
        $this->assertSame([$words], $this->paymentReceiptsRun(), 'The first payment\'s receipt says it.');

        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $person->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $next = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->nextDueOn();
        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($person, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();

        $this->assertSame([$words], $this->paymentReceiptsRun(), 'The renewal\'s receipt says it too.');
    }

    public function test_the_link_and_the_scope_that_stopped_a_donation_are_no_longer_known(): void
    {
        $this->assertNotContains('stopDonation', array_map(static fn (SinglePurposeLinkType $type): string => $type->value, SinglePurposeLinkType::cases()));
        $this->assertNotContains('stopDonationLink', array_map(static fn (TokenScope $scope): string => $scope->value, TokenScope::cases()));
    }

    /**
     * Begin a checkout of a purchase, as the payer's browser does.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @return TestResponse<Response>
     */
    private function begin(string $purchaseId, string $secret): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.bin2hex(random_bytes(6))]);
    }

    /**
     * Put another person on record who signs in with an address.
     *
     * @param  string  $address  The address.
     */
    private function givenSignIn(string $address): void
    {
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($this->people->person(), $address));
    }

    /**
     * Run each receipt of a payment this test caused, as the worker does, each taken off the queue: what
     * each says about the lines it paid.
     *
     * @return list<string>
     */
    private function paymentReceiptsRun(): array
    {
        $before = count($this->notifier->sent);
        foreach (DB::table('jobs')->where('id', '>', $this->firstJob)->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendLedgerNotice::class]]) : null;
            if ($job instanceof SendLedgerNotice) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendLedgerNotice'), fn (): mixed => $this->app->call([$job, 'handle']));
                DB::table('jobs')->where('id', $row->id)->delete();
            }
        }
        $sent = array_filter(array_slice($this->notifier->sent, $before), static fn (array $sent): bool => $sent['key'] === LedgerNotices::PAYMENT_RECEIVED);

        return array_values(array_map(static fn (array $sent): string => (string) ($sent['target']->parameters[LedgerNotices::NOTES] ?? ''), $sent));
    }

    /**
     * Run each notice of a holding this test asked for, as the worker does, each taken off the queue: the
     * notices of an item taken that were sent.
     *
     * @return list<NotificationTarget>
     */
    private function itemNoticesRun(): array
    {
        $before = count($this->notifier->sent);
        foreach (DB::table('jobs')->where('id', '>', $this->firstJob)->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendRecurringItemNotice::class]]) : null;
            if ($job instanceof SendRecurringItemNotice) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendRecurringItemNotice'), fn (): mixed => $this->app->call([$job, 'handle']));
                DB::table('jobs')->where('id', $row->id)->delete();
            }
        }

        return array_values(array_map(static fn (array $sent): NotificationTarget => $sent['target'], array_filter(array_slice($this->notifier->sent, $before), static fn (array $sent): bool => $sent['key'] === RecurringItemNotices::TAKEN)));
    }

    /**
     * Run each set-up link asked for since the last look, as the sign-in pages' worker does, each taken off
     * the queue: the people they went to, by public id, in the order asked.
     *
     * @return list<string>
     */
    private function setUpLinksRun(): array
    {
        $ids = [];
        foreach (DB::table('jobs')->where('id', '>', $this->lastJob)->orderBy('id')->get() as $row) {
            $this->lastJob = max($this->lastJob, (int) $row->id);
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSetUpLink::class]]) : null;
            if ($job instanceof SendSetUpLink) {
                $ids[] = $job->personId;
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSetUpLink'), fn (): mixed => $this->app->call([$job, 'handle']));
                DB::table('jobs')->where('id', $row->id)->delete();
            }
        }

        return $ids;
    }
}
