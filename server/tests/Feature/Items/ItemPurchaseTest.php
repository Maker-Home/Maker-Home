<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\ItemPurchase;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Items\DonationReceipts;
use App\Services\Items\DonationStopLinks;
use App\Services\Items\RecurringItemReader;
use App\Services\Payments\PaymentMethods;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * An item bought with a card entered (docs/design.md POR-20, PAY-18, PAY-24, SEC-14, SEC-32): a visitor's
 * purchase of an item anyone may take, paid once and monthly, to its end; an item not open to anyone
 * answered as not found; what a caller may send, the repeat, and the limit on the address typed; the
 * receipt of a donation; an earlier purchase named that does not exist, written as a refused credential
 * and counted once, as a failure of the class; and the link in a monthly donation's receipt that reads and stops that one
 * donation and nothing else, and works no more once it has ended.
 */
final class ItemPurchaseTest extends ItemPurchasesTestCase
{
    use GuessesCountedOnce;

    public function test_a_visitor_gives_once_and_one_person_one_paid_line_and_one_receipt_are_made_and_nothing_is_held(): void
    {
        $donation = $this->items->donation(once: null, monthly: null);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'amount' => 1500]);
        $started = $this->buy($donation, $body)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('purchase.type', 'item')->assertJsonPath('purchase.subject.type', 'item')->assertJsonPath('purchase.subject.id', $donation->public_id)
            ->assertJsonPath('purchase.savesMethod', false)->assertJsonPath('purchase.price.total.amount', 1500)->assertJsonPath('purchase.price.lines.0.type', 'donation');
        [$purchaseId, $secret] = [(string) $started->json('purchase.id'), (string) $started->json('secret')];
        $this->assertSame(0, $this->peopleAt($body['email']), 'Nothing of a person is made before it is paid.');

        $this->payFor($purchaseId, $secret);

        $purchase = $this->purchase($purchaseId);
        $this->assertNotNull($purchase->completed_at);
        $person = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertSame('Sample Giver', $person->display_name);
        $this->assertSame(1, $this->peopleAt($body['email']));
        $this->assertNull($this->app->make(SignInAddresses::class)->of($person), 'A visitor\'s gift gives no sign-in.');
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($person), 'A gift paid once saves no card.');
        $lines = $this->stored(InvoiceLine::class)->whereIn('invoice_id', $this->stored(Invoice::class)->where('payer_person_id', $person->id)->select('id'))->get();
        $this->assertCount(1, $lines);
        $line = $lines->sole();
        $this->assertInstanceOf(InvoiceLine::class, $line);
        $this->assertSame(InvoiceLineType::Donation, $line->type);
        $this->assertSame($donation->public_id, $line->for_record, 'A gift paid once is a line whose record is the item.');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $person->id)->count());
        $this->assertSame(0, DB::table('purchase_details')->where('purchase_id', $purchase->id)->count(), 'What was typed is kept no longer than the purchase is open.');

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $this->assertSame($person->id, $receipts[0]->recipient->person?->id);
        $this->assertSame('$15.00', $receipts[0]->parameters['amount']);
        $this->assertSame('', $receipts[0]->secrets[DonationReceipts::STOP], 'A gift given once carries no link to stop it.');
        $this->assertSame([], $this->runReceipts(), 'One receipt for one gift.');
    }

    public function test_a_visitor_buys_an_item_that_is_no_donation_once_and_one_paid_line_of_the_item_is_made_and_no_receipt_of_a_donation(): void
    {
        $item = $this->items->soldOnce(once: 2500, takenBy: ItemTakenBy::Anyone);
        $body = $this->visitor(['itemPriceId' => $this->priceId($item, ItemPriceTerm::Once)]);
        $started = $this->buy($item, $body)->assertStatus(201)->assertJsonPath('purchase.type', 'item')->assertJsonPath('purchase.subject.id', $item->public_id)
            ->assertJsonPath('purchase.savesMethod', false)->assertJsonPath('purchase.price.total.amount', 2500)->assertJsonPath('purchase.price.lines.0.type', 'fee');
        [$purchaseId, $secret] = [(string) $started->json('purchase.id'), (string) $started->json('secret')];

        $this->payFor($purchaseId, $secret);

        $purchase = $this->purchase($purchaseId);
        $this->assertNotNull($purchase->completed_at);
        $person = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $lines = $this->stored(InvoiceLine::class)->whereIn('invoice_id', $this->stored(Invoice::class)->where('payer_person_id', $person->id)->select('id'))->get();
        $this->assertCount(1, $lines);
        $line = $lines->sole();
        $this->assertInstanceOf(InvoiceLine::class, $line);
        $this->assertSame([InvoiceLineType::Fee, $item->public_id, 2500, null], [$line->type, $line->for_record, $line->amount, $line->term_starts_on]);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $person->id)->count(), 'Nothing recurring is made.');
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($person), 'A price paid once saves no card.');
        $this->assertSame([], $this->runReceipts(), 'An item that is no donation sends no receipt of a donation.');
    }

    public function test_a_visitor_gives_monthly_and_one_person_one_recurring_item_and_one_saved_card_are_made_and_the_link_stops_it(): void
    {
        $donation = $this->items->donation(once: 500, monthly: null);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly), 'amount' => 2500]);
        $this->buy($donation, [...$body, 'amount' => 0])->assertStatus(400);
        [$purchaseId, $secret] = $this->bought($donation, $body);
        $this->assertTrue($this->purchase($purchaseId)->saves_method, 'A recurring price saves the card entered.');
        $kept = $this->stored(ItemPurchase::class)->where('purchase_id', $this->purchase($purchaseId)->id)->sole();
        $this->assertInstanceOf(ItemPurchase::class, $kept);
        $this->assertSame(2500, $kept->amount);

        $this->payFor($purchaseId, $secret);

        $purchase = $this->purchase($purchaseId);
        $person = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertNotNull($this->app->make(PaymentMethods::class)->savedFor($person), 'The card entered is saved, so it renews by itself.');
        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $person->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->assertSame(2500, $holding->amount);
        $this->assertSame($person->id, $holding->payer_person_id);
        $this->assertSame($this->fixture->day(0), $holding->counted_from, 'A donation is counted from the day it is given.');
        $this->assertSame(1, $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->count(), 'The payment records its first span.');
        $this->read($purchaseId, $secret)->assertJsonPath('state', 'completed')->assertJsonPath('made.1.type', 'recurringItem')->assertJsonPath('made.1.id', $holding->public_id);
        $line = $this->stored(InvoiceLine::class)->where('for_record', $holding->public_id)->sole();
        $this->assertInstanceOf(InvoiceLine::class, $line);
        $this->assertSame(InvoiceLineType::Donation, $line->type);
        $this->assertSame(2500, $line->amount);

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts, 'A donation sends its receipt alone.');
        $stop = $receipts[0]->secrets[DonationReceipts::STOP];
        $this->assertStringStartsWith(DonationReceipts::STOP_WORDS['monthly'].' '.self::FRONTEND.DonationStopLinks::PATH.'?secret=', $stop);
        $this->assertFalse(TableText::anyHolds(['jobs'], $stop), 'The link is made in the worker, and its secret is never on the queue.');

        $token = $this->exchanged(rawurldecode(substr($stop, strpos($stop, 'secret=') + 7)));
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $token)->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store')->assertJsonPath('amount.amount', 2500)->assertJsonPath('state', 'active');
        $other = $this->otherDonation();
        $this->callOperation('GET', '/api/v1/recurringItems/'.$other->public_id, headers: $token)->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$other->public_id.'/end', headers: $token)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/recurringItems', headers: $token)->assertStatus(403);
        $this->assertNull($other->fresh()?->ending_asked_at, 'The link stops no other donation.');

        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/end', headers: $token)->assertStatus(200)->assertJsonPath('state', 'ended');
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $token)->assertStatus(401);
        $this->assertFalse($this->app->make(DonationStopLinks::class)->stands($holding->public_id), 'The link dies when the donation ends.');
    }

    public function test_a_buyer_signed_in_buys_as_themselves_and_sends_neither_a_name_nor_an_email(): void
    {
        $donation = $this->items->donation(once: 500, monthly: null);
        $person = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $person);

        $this->buy($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'name' => 'Sample Name'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.name', 'This is on record already, so it is not sent when signed in.');
        [$purchaseId, $secret] = $this->bought($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)], $as);
        $this->payFor($purchaseId, $secret);

        $this->assertSame($person->id, $this->purchase($purchaseId)->buyer_person_id, 'No second person is made.');
        $this->assertCount(1, $this->runReceipts());
    }

    public function test_a_gift_given_with_the_saved_method_sends_its_receipt_alone(): void
    {
        $donation = $this->items->donation(once: null, monthly: null);
        $member = $this->people->withSignIn();
        $this->savedFake($member, $this->plugin);
        [, $as] = $this->signedIn(person: $member);
        $price = $this->items->term($donation, ItemPriceTerm::Monthly)->public_id;

        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $price, 'amount' => 1800], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts, 'A donation sends its receipt and no notice of an item taken.');
        $this->assertSame('$18.00', $receipts[0]->parameters['amount']);
        $this->assertStringStartsWith(DonationReceipts::STOP_WORDS['monthly'], $receipts[0]->secrets[DonationReceipts::STOP], 'A monthly gift\'s receipt carries the link that stops it.');
    }

    public function test_an_item_not_open_to_anyone_is_answered_as_one_that_does_not_exist_and_one_not_offered_is_refused(): void
    {
        $forMembers = $this->items->donation(once: 500, takenBy: ItemTakenBy::MembersInGoodStanding);
        $numbered = $this->items->item(monthly: 600, numbered: true, takenBy: ItemTakenBy::Anyone);
        $notOffered = $this->items->donation(once: 500);
        DB::transaction(static function () use ($notOffered): void {
            $notOffered->offered = false;
            $notOffered->save();
        });
        $before = $this->stored(Purchase::class)->count();

        $missing = $this->callOperation('POST', '/api/v1/items/'.$this->unknownId()->value.'/purchases', $this->visitor(['itemPriceId' => $this->priceId($forMembers, ItemPriceTerm::Once)]))->assertStatus(404);
        foreach ([[$forMembers, ItemPriceTerm::Once], [$numbered, ItemPriceTerm::Yearly]] as [$item, $term]) {
            $answer = $this->buy($item, $this->visitor(['itemPriceId' => $this->priceId($item, $term)]))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($missing->json('error.message'), $answer->json('error.message'), 'Nothing of an item for members is told.');
        }
        $this->buy($notOffered, $this->visitor(['itemPriceId' => $this->priceId($notOffered, ItemPriceTerm::Once)]))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.item.edit');
        $this->assertSame($before, $this->stored(Purchase::class)->count());
    }

    public function test_each_refusal_of_what_is_sent(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicWriting), 1000);
        $donation = $this->items->donation(once: 500, monthly: null, offersOnce: true);
        $tote = $this->items->item(yearly: 6000, numbered: false, takenBy: ItemTakenBy::Anyone);
        $before = $this->stored(Purchase::class)->count();

        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'extra' => true]))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->buy($donation, $this->visitor(['itemPriceId' => 'not an id']))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->buy($donation, $this->visitor())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->buy($donation, $this->visitor(['term' => 'once']))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->buy($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'name' => 'Sample Giver'])->assertStatus(400)->assertJsonPath('error.fields.email', 'This is asked of a person who is not signed in.');
        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'email' => 'not an address']))->assertStatus(400);
        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'amount' => 900]))->assertStatus(400)->assertJsonPath('error.fields.amount', 'Not for this price.');
        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]))->assertStatus(400)->assertJsonPath('error.fields.amount', 'Needed for this price.');
        $this->buy($tote, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->buy($tote, $this->visitor(['itemPriceId' => $this->unknownId()->value]))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'replacementFor' => ['purchaseId' => $this->unknownId()->value, 'secret' => 'not-a-secret']]))->assertStatus(404);
        $this->assertSame($before, $this->stored(Purchase::class)->count(), 'Nothing refused opened a purchase.');

        $this->bought($tote, $this->visitor(['itemPriceId' => $this->priceId($tote, ItemPriceTerm::Yearly)]));
    }

    public function test_a_repeat_with_the_same_key_answers_the_first_and_opens_one_purchase(): void
    {
        $donation = $this->items->donation(once: 500);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]);
        $headers = ['Idempotency-Key' => 'give-'.$this->unknownId()->value];
        $before = $this->stored(Purchase::class)->count();

        $first = $this->buy($donation, $body, $headers)->assertStatus(201);
        $again = $this->buy($donation, $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('purchase.id'), $again->json('purchase.id'));
        $this->assertSame($before + 1, $this->stored(Purchase::class)->count());
    }

    public function test_a_visitor_going_back_replaces_their_purchase_and_one_whose_secret_is_not_theirs_is_not_found(): void
    {
        $donation = $this->items->donation(once: 500);
        [$firstId, $firstSecret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]));

        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'replacementFor' => ['purchaseId' => $firstId, 'secret' => 'not-the-secret']]))->assertStatus(404);
        $this->assertNull($this->purchase($firstId)->canceled_at);
        $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]]));
        $this->assertNotNull($this->purchase($firstId)->canceled_at, 'The earlier purchase is replaced.');
    }

    public function test_an_earlier_purchase_named_that_does_not_exist_is_written_once_and_counted_once_as_a_failure(): void
    {
        $donation = $this->items->donation(once: 500);
        $price = $this->priceId($donation, ItemPriceTerm::Once);
        [$firstId, $firstSecret] = $this->bought($donation, $this->visitor(['itemPriceId' => $price]));
        $guessed = 'AGuessedSecretOfAnEarlierPurchase';
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->buy($donation, $this->visitor(['itemPriceId' => $price, 'replacementFor' => ['purchaseId' => $this->unknownId()->value, 'secret' => $guessed]])),
            [404, 'notFound'],
            fn (): TestResponse => $this->buy($donation, $this->visitor(['itemPriceId' => $price, 'replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]])),
            201,
            $guessed,
            fn (): int => $this->stored(Purchase::class)->count(),
        );
    }

    public function test_the_email_typed_is_counted_and_past_its_number_the_answer_is_over_the_limit(): void
    {
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 2);
        $this->travelTo(now()->startOfMinute()->addSeconds(5));
        $donation = $this->items->donation(once: 500);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]);

        $this->buy($donation, $body)->assertStatus(201);
        $this->buy($donation, $body)->assertStatus(201);
        $this->buy($donation, $body)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->buy($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]))->assertStatus(201);
    }

    public function test_a_monthly_receipt_s_link_is_issued_for_a_donation_alone(): void
    {
        $tote = $this->items->item(monthly: 600, numbered: false, takenBy: ItemTakenBy::Anyone);
        [$purchaseId, $secret] = $this->bought($tote, $this->visitor(['itemPriceId' => $this->priceId($tote, ItemPriceTerm::Yearly)]));
        $this->payFor($purchaseId, $secret);
        $holding = $this->stored(RecurringItem::class)->where('item_id', $tote->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);

        $this->assertNull($this->app->make(DonationStopLinks::class)->subject($holding->public_id), 'No stop link reaches a recurring item that is no donation.');
        $this->assertFalse($this->app->make(DonationStopLinks::class)->stands($holding->public_id));
        $this->assertSame([], $this->runReceipts(), 'An item that is no donation sends no donation receipt.');
        $this->assertSame(RecurringItemState::Active, $this->app->make(RecurringItemReader::class)->view($holding)->stateOn($this->fixture->day(0)));
    }

    /**
     * Read a purchase through the operation.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @return TestResponse<Response>
     */
    private function read(string $purchaseId, string $secret): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/purchases/'.$purchaseId.'?secret='.urlencode($secret))->assertStatus(200);
    }

    /**
     * Another person's monthly donation, given with their saved method.
     */
    private function otherDonation(): RecurringItem
    {
        $donation = $this->items->donation(once: null, monthly: 700);
        $giver = $this->people->withSignIn();
        [$purchaseId, $secret] = $this->bought($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)], $this->signedIn(person: $giver)[1]);
        $this->payFor($purchaseId, $secret);
        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $giver->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);

        return $holding;
    }

    /**
     * How many people's messages go to an address, ignoring case.
     *
     * @param  string  $email  The address.
     */
    private function peopleAt(string $email): int
    {
        return $this->stored(ContactPoint::class)->whereRaw('lower(value) = lower(?)', [$email])->distinct()->count('person_id');
    }
}
