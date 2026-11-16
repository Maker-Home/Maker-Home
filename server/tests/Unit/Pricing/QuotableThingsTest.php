<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use PHPUnit\Framework\TestCase;

/**
 * The registry of things anyone may ask the price of (the plan's P2-08 block): a type has one entry, a
 * type with none names nothing, and an entry that answers a thing of another type is a defect.
 */
final class QuotableThingsTest extends TestCase
{
    public function test_a_type_is_answered_by_its_entry_and_a_type_with_none_names_nothing(): void
    {
        $things = new QuotableThings;
        $things->add(InvoiceLineType::Donation, static fn (QuoteAsk $ask): ?DueItem => $ask->amount === null ? null : new DueItem(InvoiceLineType::Donation, 'sampleDonation', 'A donation', $ask->amount));
        $ask = new QuoteAsk(null, new Money(1500, 'USD'), date('Y-m-d'));

        $this->assertSame(1500, $things->find(InvoiceLineType::Donation, $ask)?->amount->amount);
        $this->assertNull($things->find(InvoiceLineType::Donation, new QuoteAsk('sampleId', null, date('Y-m-d'))));
        $this->assertNull($things->find(InvoiceLineType::ClassSeat, $ask));
        $this->assertSame([InvoiceLineType::Donation], $things->types());
    }

    public function test_a_second_entry_for_a_type_is_refused(): void
    {
        $things = new QuotableThings;
        $things->add(InvoiceLineType::Donation, static fn (QuoteAsk $ask): ?DueItem => null);

        $this->expectException(\LogicException::class);
        $things->add(InvoiceLineType::Donation, static fn (QuoteAsk $ask): ?DueItem => null);
    }

    public function test_an_entry_that_answers_another_type_is_a_defect(): void
    {
        $things = new QuotableThings;
        $things->add(InvoiceLineType::ServiceTerm, static fn (QuoteAsk $ask): DueItem => new DueItem(InvoiceLineType::Fee, 'sampleFee', 'A fee', new Money(100, 'USD')));

        $this->expectException(\LogicException::class);
        $things->find(InvoiceLineType::ServiceTerm, new QuoteAsk('sampleId', null, date('Y-m-d')));
    }
}
