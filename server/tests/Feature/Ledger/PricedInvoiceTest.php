<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\PricingQuotes;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;

/**
 * The ledger and the pricing part joined: the application binds the pricing part's quote to the seam the
 * ledger reads its prices through, so an invoice raised by hand carries the tax table's tax, and one raised
 * from a quote that took a discount code carries the discount as a price change and the tax worked out on
 * the price after it. Each line keeps the tax class it was priced in, so moving a type later never re-files
 * a past sale.
 */
final class PricedInvoiceTest extends LedgerTestCase
{
    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([PriceQuotes::class, DiscountCodes::class, FailureLimit::class, SourceLimiter::class, PricingFixture::class] as $readsSettings) {
            $this->app->forgetInstance($readsSettings);
        }
        $this->pricing = $this->app->make(PricingFixture::class);
    }

    public function test_the_application_binds_the_pricing_parts_quote_to_the_seam(): void
    {
        $this->assertInstanceOf(PricingQuotes::class, $this->app->make(PriceQuotes::class));
    }

    public function test_an_invoice_raised_by_hand_carries_the_tax_of_its_types_class(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $this->pricing->taxClass(['Sales tax' => 80000], [InvoiceLineType::Fee]);

        $response = $this->callOperationFromRead('POST', '/api/v1/invoices', [
            'personId' => $payer->public_id,
            'lines' => [['type' => 'fee', 'words' => 'A replaced blade', 'amount' => ['amount' => 1500, 'currency' => self::CURRENCY]]],
            'reason' => 'The blade broken in the shop.',
        ], $as);

        $response->assertStatus(201)
            ->assertJsonPath('lines.0.amount.amount', 1500)->assertJsonPath('lines.0.taxes.0.name', 'Sales tax')
            ->assertJsonPath('tax.amount', 120)->assertJsonPath('total.amount', 1620)->assertJsonPath('owed.amount', 1620);
    }

    public function test_an_invoice_from_a_quote_with_a_discount_code_carries_the_discount_and_the_tax_after_it(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $this->pricing->taxClass(['Sales tax' => 80000], [InvoiceLineType::Fee]);
        $code = $this->pricing->shareCode(250000);
        $item = new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A class fee', $this->ledgerRows->money(1000));

        $priced = $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$item], $this->ledgerRows->day(0), $payer->public_id, $code->code));
        $this->assertIsArray($priced, $priced instanceof Refusal ? $priced->devMessage : '');
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, $priced, $this->ledgerRows->day(0), reason: 'A class fee.'));
        $this->assertInstanceOf(Invoice::class, $invoice);

        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, null, $as)->assertOk()
            ->assertJsonPath('lines.0.amount.amount', 750)->assertJsonPath('lines.0.priceChanges.0.amount.amount', -250)
            ->assertJsonPath('lines.0.taxes.0.name', 'Sales tax')->assertJsonPath('lines.0.taxes.0.amount.amount', 60)
            ->assertJsonPath('tax.amount', 60)->assertJsonPath('total.amount', 810)->assertJsonPath('owed.amount', 810);
    }

    public function test_a_line_set_apart_in_a_class_of_its_own_is_taxed_by_it_and_keeps_its_key(): void
    {
        $payer = $this->people->person();
        $usual = $this->pricing->taxClass(['Sales tax' => 80000], [InvoiceLineType::Fee]);
        $apart = $this->pricing->taxClass(['Use tax' => 50000]);
        $items = [
            new DueItem(InvoiceLineType::Fee, $payer->public_id, 'Goods taken home', $this->ledgerRows->money(1000)),
            new DueItem(InvoiceLineType::Fee, $payer->public_id, 'Time on a machine', $this->ledgerRows->money(1000), taxClassKey: $apart->key),
        ];

        $priced = $this->app->make(PriceQuotes::class)->quote(new PriceRequest($items, $this->ledgerRows->day(0), $payer->public_id, null));
        $this->assertIsArray($priced, $priced instanceof Refusal ? $priced->devMessage : '');
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, $priced, $this->ledgerRows->day(0), reason: 'A class\'s materials.'));
        $this->assertInstanceOf(Invoice::class, $invoice);

        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->orderBy('position')->get();
        $this->assertSame([$usual->key, $apart->key], $lines->pluck('tax_class_key')->all());
        $this->assertSame(['Sales tax', 'Use tax'], $lines->map(fn (InvoiceLine $line): string => (string) $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $line->id)->value('name'))->all());
    }

    public function test_an_invoice_raised_by_hand_keeps_the_class_of_each_line_when_the_type_is_later_moved(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $before = $this->pricing->taxClass(['Sales tax' => 80000], [InvoiceLineType::Fee]);
        $untaxed = $this->pricing->taxClass([], [InvoiceLineType::MaterialsFee], taxed: false);

        $response = $this->callOperationFromRead('POST', '/api/v1/invoices', [
            'personId' => $payer->public_id,
            'lines' => [
                ['type' => 'fee', 'words' => 'A replaced blade', 'amount' => ['amount' => 1500, 'currency' => self::CURRENCY]],
                ['type' => 'materialsFee', 'words' => 'Wood for a class', 'amount' => ['amount' => 2000, 'currency' => self::CURRENCY]],
            ],
            'reason' => 'The blade broken in the shop, and the wood used.',
        ], $as);
        // 8% of 15.00 is 1.20; the materials are untaxed.
        $response->assertStatus(201)->assertJsonPath('tax.amount', 120)->assertJsonPath('total.amount', 3620);
        $after = $this->pricing->taxClass([], [InvoiceLineType::Fee, InvoiceLineType::MaterialsFee], taxed: false);

        $invoice = $this->stored(Invoice::class)->where('public_id', (string) $response->json('id'))->sole();
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->orderBy('position')->get();
        $this->assertSame([$before->key, $untaxed->key], $lines->pluck('tax_class_key')->all());
        $this->assertNotSame($before->key, $after->key);
    }
}
