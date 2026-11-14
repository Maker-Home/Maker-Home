<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing;

use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use PHPUnit\Framework\TestCase;

/**
 * The registry of things anyone may ask the price of (the plan's P2-08 block): a kind has one entry, a
 * kind with none names nothing, and an entry that answers a thing of another kind is a defect.
 */
final class QuotableThingsTest extends TestCase
{
    public function test_a_kind_is_answered_by_its_entry_and_a_kind_with_none_names_nothing(): void
    {
        $things = new QuotableThings;
        $things->add(InvoiceLineKind::Donation, static fn (QuoteAsk $ask): ?DueItem => $ask->amount === null ? null : new DueItem(InvoiceLineKind::Donation, 'sampleDonation', 'A donation', $ask->amount));
        $ask = new QuoteAsk(null, new Money(1500, 'USD'), date('Y-m-d'));

        $this->assertSame(1500, $things->find(InvoiceLineKind::Donation, $ask)?->amount->amount);
        $this->assertNull($things->find(InvoiceLineKind::Donation, new QuoteAsk('sampleId', null, date('Y-m-d'))));
        $this->assertNull($things->find(InvoiceLineKind::ClassSeat, $ask));
        $this->assertSame([InvoiceLineKind::Donation], $things->kinds());
    }

    public function test_a_second_entry_for_a_kind_is_refused(): void
    {
        $things = new QuotableThings;
        $things->add(InvoiceLineKind::Donation, static fn (QuoteAsk $ask): ?DueItem => null);

        $this->expectException(\LogicException::class);
        $things->add(InvoiceLineKind::Donation, static fn (QuoteAsk $ask): ?DueItem => null);
    }

    public function test_an_entry_that_answers_another_kind_is_a_defect(): void
    {
        $things = new QuotableThings;
        $things->add(InvoiceLineKind::ServiceTerm, static fn (QuoteAsk $ask): DueItem => new DueItem(InvoiceLineKind::Fee, 'sampleFee', 'A fee', new Money(100, 'USD')));

        $this->expectException(\LogicException::class);
        $things->find(InvoiceLineKind::ServiceTerm, new QuoteAsk('sampleId', null, date('Y-m-d')));
    }
}
