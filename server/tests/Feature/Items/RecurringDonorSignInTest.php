<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Billing\BillingSchedule;
use App\Services\Items\DonationReceipts;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItemStopSentences;
use App\Support\Notifications\NotificationTarget;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeActorContext;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * A visitor's recurring purchase is stopped signed in (docs/design.md SVC-2, PAY-18, MEM-4, SEC-14): a
 * visitor who buys at a recurring price, a donation or any other item, is given the email they typed as
 * their first sign-in address and is sent the set-up link once, when the first payment is confirmed, and
 * never again for a later payment; a person who signs in already and a gift given once are sent none. A
 * visitor's recurring price with an address on file is refused, to sign in first, as joining refuses it,
 * written and counted once as a failure; a price paid once is answered as any other. Each receipt of a
 * recurring donation, and the notice of a recurring item taken, says it is stopped by signing in, at the
 * Store's address, and, while the person has not set up their sign-in, that a separate email lets them do
 * so; none carries a link. The type of link and the scope that once stopped a donation are no longer known.
 */
final class RecurringDonorSignInTest extends ItemPurchasesTestCase
{
    use GuessesCountedOnce;

    /** The last job looked at by {@see setUpLinksRun()}. */
    private int $lastJob = 0;

    /** The last job on the queue before the test began, so a test runs only its own notices. */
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

        $signIn = $this->app->make(SignInAddresses::class)->of($person);
        $this->assertSame(mb_strtolower((string) $body['email']), mb_strtolower((string) $signIn?->value), 'The email typed is their first sign-in address.');
        $this->assertNull($signIn?->confirmed_at, 'Nobody has confirmed it yet.');
        $this->assertSame([$person->public_id], $this->setUpLinksRun(), 'The set-up link is sent once.');
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === SignInPagesNotices::SET_UP_LINK));
        $this->assertCount(1, $sent);
        $setUpLink = (string) ($sent[0]['target']->secrets['link'] ?? '');
        $this->assertNotSame('', $setUpLink);
        $this->assertFalse(TableText::anyHolds(['jobs'], $setUpLink), 'The link is made in the worker, never on the queue.');

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $words = DonationReceipts::STOP_WORDS['monthly'].' at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'. '.RecurringItemStopSentences::SET_UP_WORDS;
        $this->assertSame($words, $receipts[0]->parameters[DonationReceipts::STOP]);
        $this->assertSame([], $receipts[0]->secrets, 'The receipt carries no link.');
        $this->assertStringNotContainsString($setUpLink, implode(' ', $receipts[0]->parameters));
        $this->assertSame($links, DB::table('single_purpose_links')->count(), 'No single-purpose link is made for the donation.');

        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $person->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $next = (string) $this->app->make(RecurringItemReader::class)->view($holding)->facts->nextDueOn();
        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($person, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();

        $again = $this->runReceipts();
        $this->assertCount(1, $again, 'The second month is paid, with its receipt.');
        $this->assertSame($words, $again[0]->parameters[DonationReceipts::STOP], 'Until they set up their sign-in, the receipt says how.');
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
        $this->assertSame(DonationReceipts::STOP_WORDS['monthly'].' at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'.', $receipts[0]->parameters[DonationReceipts::STOP]);
    }

    public function test_a_visitor_who_gives_once_is_given_no_sign_in_and_sent_no_set_up_link(): void
    {
        $donation = $this->items->donation(once: 500, monthly: null);
        [$purchaseId, $secret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]));
        $this->payFor($purchaseId, $secret);
        $person = $this->stored(Person::class)->whereKey($this->purchase($purchaseId)->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);

        $this->assertNull($this->app->make(SignInAddresses::class)->of($person));
        $this->assertSame([], $this->setUpLinksRun());
        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $this->assertSame('', $receipts[0]->parameters[DonationReceipts::STOP], 'A gift given once says nothing of stopping it.');
    }

    public function test_a_visitor_s_recurring_price_with_an_address_on_file_is_refused_to_sign_in_first_and_counted_once_as_a_failure(): void
    {
        $member = $this->people->withSignIn();
        $onFile = (string) $this->app->make(SignInAddresses::class)->of($member)?->value;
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
        $onFile = (string) $this->app->make(SignInAddresses::class)->of($this->people->withSignIn())?->value;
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

        $this->assertNull($this->app->make(SignInAddresses::class)->of($person)?->confirmed_at);
        $this->assertNotNull($this->app->make(SignInAddresses::class)->of($person), 'The email typed is their first sign-in address.');
        $this->assertSame([$person->public_id], $this->setUpLinksRun(), 'The set-up link is sent once.');
        $this->assertSame([], $this->runReceipts(), 'It is no donation.');
        $taken = $this->itemNoticesRun();
        $this->assertCount(1, $taken);
        $this->assertSame(RecurringItemNotices::STOP_LEAD.' at '.self::FRONTEND.RecurringItemStopSentences::STORE_PATH.'. '.RecurringItemStopSentences::SET_UP_WORDS, $taken[0]->parameters[RecurringItemNotices::STOP]);
        $this->assertSame([], $this->setUpLinksRun(), 'Nothing more is sent.');
    }

    public function test_the_link_and_the_scope_that_stopped_a_donation_are_no_longer_known(): void
    {
        $this->assertNotContains('stopDonation', array_map(static fn (SinglePurposeLinkType $type): string => $type->value, SinglePurposeLinkType::cases()));
        $this->assertNotContains('stopDonationLink', array_map(static fn (TokenScope $scope): string => $scope->value, TokenScope::cases()));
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
