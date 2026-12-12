<?php

declare(strict_types=1);

namespace Tests\Unit\Stubs;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Tests\Support\Stubs\FakeDonationOffers;
use Tests\Support\Stubs\FakePriceQuotes;
use Tests\Support\Stubs\FakeRecoveryCaseRepository;
use Tests\Support\Stubs\FakeSinglePurposeLinkRepository;
use Tests\TestCase;

/**
 * The fakes of the stubs' contracts answer what each contract allows, refusals included, so a part built on one can
 * drive its own refusal paths: a quote refused with each of its codes, or priced with adjustments and
 * taxes; a case refused, kept with its cause and closed; a link refused; a donation that is not above
 * nothing refused.
 */
final class StubFakesTest extends TestCase
{
    public function test_the_fake_price_quote_prices_at_list_price_or_with_what_the_test_sets(): void
    {
        $quotes = new FakePriceQuotes;
        $fee = new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A sample fee', new Money(5000, 'USD'));
        $other = new DueItem(InvoiceLineType::Fee, 'otherFee', 'Another sample fee', new Money(300, 'USD'));
        $quotes->adjust('sampleFee', [new PriceAdjustment(new Money(-1000, 'USD'), 'A sample code', 'sampleCodes')]);
        $quotes->tax('sampleFee', [new LineTax('Sample tax', 60000, new Money(240, 'USD'))]);

        $lines = $quotes->quote(new PriceRequest([$fee, $other], now()->toDateString()));

        $this->assertIsArray($lines);
        $this->assertSame([4240, 300], [$lines[0]->total()->amount, $lines[1]->total()->amount]);
        $this->assertCount(1, $quotes->requests);
    }

    public function test_the_fake_price_quote_is_refused_with_each_code_its_contract_names_and_no_other(): void
    {
        $item = new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A sample fee', new Money(5000, 'USD'));
        foreach ([RefusalCode::PriceUnavailable, RefusalCode::CodeRefused, RefusalCode::CurrencyRefused] as $code) {
            $quotes = new FakePriceQuotes;
            $quotes->refuseWith($code);
            $this->assertRefused($code, $quotes->quote(new PriceRequest([$item], now()->toDateString())));
        }

        $this->expectException(\InvalidArgumentException::class);
        (new FakePriceQuotes)->refuseWith(RefusalCode::NotFound);
    }

    public function test_the_fake_cases_keep_the_cause_open_one_case_for_a_thing_and_a_new_one_after_closing(): void
    {
        $cases = new FakeRecoveryCaseRepository;
        $opening = new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'sampleMembership', 'samplePayer', ['sampleLine'], RecoveryCause::ofFailure(PaymentFailureReason::NeverWorks), 'sampleCharge');

        $first = $cases->open($opening);
        $this->assertIsString($first);
        $this->assertSame($first, $cases->open($opening));
        $this->assertSame(RecoveryCause::NeverWorks, $cases->opened[$first]->cause);
        $cases->close($first);
        $this->assertNull($cases->findOpenCase(InvoiceLineType::MembershipTerm, 'sampleMembership'));
        $this->assertNotSame($first, $cases->open($opening));

        $cases->refuse();
        $this->assertRefused(RefusalCode::Unavailable, $cases->open($opening));
    }

    public function test_a_case_names_the_failed_charge_exactly_when_there_was_one(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'sampleMembership', 'samplePayer', ['sampleLine'], RecoveryCause::NoSavedMethod, 'sampleCharge');
    }

    public function test_a_case_of_a_failed_charge_names_the_charge(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'sampleMembership', 'samplePayer', ['sampleLine'], RecoveryCause::TryAgainLater);
    }

    public function test_the_fake_links_are_refused_with_each_code_the_contract_names(): void
    {
        foreach ([RefusalCode::Unavailable, RefusalCode::NotFound] as $code) {
            $links = new FakeSinglePurposeLinkRepository;
            $links->refuseWith($code);
            $this->assertRefused($code, $links->issue(SinglePurposeLinkType::PayOverdue, 'sampleCase'));
            $this->assertSame([], $links->issued);
        }
    }

    public function test_the_fake_donations_refuse_another_price_an_amount_left_out_not_above_nothing_or_in_another_currency(): void
    {
        $offers = new FakeDonationOffers;
        $price = FakeDonationOffers::PRICE_ID;

        $this->assertInstanceOf(DueItem::class, $offers->getDueItem($price, new Money(500, 'USD'), null));
        $this->assertRefused(RefusalCode::UnknownReference, $offers->getDueItem('anotherPriceOfADonation', new Money(500, 'USD'), null));
        $this->assertRefused(RefusalCode::InvalidArgument, $offers->getDueItem($price, null, null));
        $this->assertRefused(RefusalCode::InvalidArgument, $offers->getDueItem($price, new Money(0, 'USD'), null));
        $this->assertRefused(RefusalCode::InvalidArgument, $offers->getDueItem($price, new Money(-500, 'USD'), null));
        $this->assertRefused(RefusalCode::CurrencyRefused, $offers->getDueItem($price, new Money(500, 'EUR'), null));
    }

    /**
     * Assert that an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  string|DueItem|Refusal|array<mixed>  $result  What the fake answered.
     */
    private function assertRefused(RefusalCode $code, string|DueItem|Refusal|array $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }
}
