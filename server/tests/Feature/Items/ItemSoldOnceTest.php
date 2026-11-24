<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Services\Ledger\LedgerReader;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Support\Ledger\LineTax;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\RecurringItemFixture;

/**
 * An item that is no donation, sold once (docs/design.md POR-20, SVC-1, SVC-3): taken with the saved
 * method, it raises one invoice of one line of the type `fee` whose record is the item, at its price, in
 * the item's own tax class and taxed as the price quote prices it, for no days, and holds nothing; the
 * same key charges once; a second buy later is an invoice of its own; and it is refused to a member not
 * in good standing, as the item's "who can buy it" says. An item that names no class has its line taxed in
 * the class of an item's term, by the real tax table (PAY-67).
 */
final class ItemSoldOnceTest extends RecurringItemsTestCase
{
    public function test_a_member_buys_an_item_once_with_the_saved_card_and_one_taxed_line_is_charged_once_for_two_presses(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $class = $this->app->make(PricingFixture::class)->taxClass(['Sales tax' => 70000]);
        $item = $this->items->soldOnce(once: 2500, monthly: 300, taxClassKey: $class->key);
        $once = $this->items->term($item, ItemPriceTerm::Once);
        $this->quotes->tax($item->public_id, [new LineTax('Sales tax', 70000, new Money(175, self::CURRENCY))]);
        $held = $this->stored(RecurringItem::class)->count();
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $headers = [...$as, 'Idempotency-Key' => 'once-'.$this->unknownId()->value];

        $body = $this->shownTake($member->public_id, ['itemPriceId' => $once->public_id], $headers);
        $first = $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)
            ->assertJsonPath('recurringItem', null)->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', 2675);
        $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)->assertJsonPath('charge.id', $first->json('charge.id'));

        $this->work();

        $this->assertSame($held, $this->stored(RecurringItem::class)->count(), 'Nothing recurring is made.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'Two presses with one key charge once.');
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('public_id', $first->json('charge.id'))->sole()->state);
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->sole();
        $this->assertInstanceOf(Invoice::class, $invoice);
        $lines = $this->linesOf($invoice);
        $this->assertCount(1, $lines);
        $this->assertSame([InvoiceLineType::Fee, $item->public_id, 2500, null, null, $class->key], [$lines[0]->type, $lines[0]->for_record, $lines[0]->amount, $lines[0]->term_starts_on, $lines[0]->term_ends_on, $lines[0]->tax_class_key]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'The saved card paid it, the tax with it.');
        $asked = end($this->quotes->requests);
        $this->assertNotFalse($asked);
        $this->assertSame([InvoiceLineType::Fee, $class->key, null], [$asked->items[0]->type, $asked->items[0]->taxClassKey, $asked->items[0]->term], 'Its line is priced in the item\'s own class, for no days.');
    }

    public function test_an_item_that_names_no_class_has_its_once_line_taxed_in_the_class_of_an_item_s_term_by_the_real_tax_table(): void
    {
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->forgetHoldings();
        $this->holdings = $this->app->make(RecurringItemFixture::class);
        // The table of which class each type of line is in is shared by the run, so the two types are put
        // back where they were: a fee left taxed would tax every later test's fees.
        $this->inTheirClassesAfter([InvoiceLineType::ItemTerm, InvoiceLineType::Fee], function (): void {
            $pricing = $this->app->make(PricingFixture::class);
            $termClass = $pricing->taxClass(['Sales tax' => 70000], [InvoiceLineType::ItemTerm]);
            $pricing->taxClass(['Fee tax' => 30000], [InvoiceLineType::Fee]);
            $member = $this->member();
            $item = $this->items->soldOnce(once: 2000);
            $this->assertNull($item->tax_class_key);

            $taken = $this->holdings->taken($member, $this->items->term($item, ItemPriceTerm::Once));
            $this->assertNull($taken->holding);
            $this->assertInstanceOf(Charge::class, $taken->charge);
            $this->work();

            $invoice = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->sole();
            $this->assertInstanceOf(Invoice::class, $invoice);
            $line = $this->linesOf($invoice)[0];
            $this->assertSame([InvoiceLineType::Fee, $termClass->key], [$line->type, $line->tax_class_key], 'A line of type fee, in the class of an item\'s term.');
            $this->assertSame(2140, $this->stored(Charge::class)->whereKey($taken->charge->id)->sole()->amount, 'Taxed at that class\'s rate, not the fee\'s.');
            $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        });
    }

    public function test_a_second_buy_later_is_an_invoice_of_its_own(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $once = $this->items->term($this->items->soldOnce(once: 500), ItemPriceTerm::Once);
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';

        $this->callOperation('POST', $path, $this->shownTake($member->public_id, ['itemPriceId' => $once->public_id], $as), [...$as, 'Idempotency-Key' => 'first-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $this->travelTo(now()->addDays(3));
        $this->callOperation('POST', $path, $this->shownTake($member->public_id, ['itemPriceId' => $once->public_id], $as), [...$as, 'Idempotency-Key' => 'again-'.$this->unknownId()->value])->assertStatus(202)
            ->assertJsonPath('recurringItem', null)->assertJsonPath('charge.amount.amount', 500);
        $this->work();

        $invoices = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->orderBy('id')->get()->all();
        $this->assertCount(2, $invoices, 'Each buy is its own invoice.');
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $member->id)->where('state', PaymentsChargeState::Succeeded->value)->count());
        foreach ($invoices as $invoice) {
            $this->assertInstanceOf(Invoice::class, $invoice);
            $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        }
    }

    public function test_the_preview_shows_the_price_and_a_member_not_in_good_standing_is_refused(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $once = $this->items->term($this->items->soldOnce(once: 2500), ItemPriceTerm::Once);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/previewTake', ['itemPriceId' => $once->public_id], $as)->assertStatus(200)
            ->assertJsonPath('startsOn', null)->assertJsonPath('endsOn', null)->assertJsonPath('total.amount', 2500)->assertJsonPath('charges', true);

        $nonmember = $this->people->withSignIn();
        $this->savedFake($nonmember, $this->plugin);
        [, $theirs] = $this->signedIn(person: $nonmember);
        $this->callOperation('POST', '/api/v1/people/'.$nonmember->public_id.'/recurringItems/take', $this->shownTake($nonmember->public_id, ['itemPriceId' => $once->public_id], [...$theirs, 'Idempotency-Key' => 'refused-'.$this->unknownId()->value]), [...$theirs, 'Idempotency-Key' => 'refused-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'notInGoodStanding');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $nonmember->id)->count());

        $anyone = $this->items->term($this->items->soldOnce(once: 700, takenBy: ItemTakenBy::Anyone), ItemPriceTerm::Once);
        $this->callOperation('POST', '/api/v1/people/'.$nonmember->public_id.'/recurringItems/previewTake', ['itemPriceId' => $anyone->public_id], $theirs)->assertStatus(200)
            ->assertJsonPath('total.amount', 700);
    }

    /**
     * Do some work that puts types of line in classes, and put each type back in the class it was in.
     *
     * @param  list<InvoiceLineType>  $types  The types the work places.
     * @param  \Closure(): void  $work  The work.
     */
    private function inTheirClassesAfter(array $types, \Closure $work): void
    {
        $table = $this->app->make(TaxTable::class);
        $before = $table->typeClasses();
        try {
            $work();
        } finally {
            foreach ($types as $type) {
                $class = $before[$type->value];
                $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, $class, $class?->taxed === true ? PricingFixture::ADVICE : null));
            }
        }
    }
}
