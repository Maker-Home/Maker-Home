<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Items\RecurringItemReader;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;

/**
 * Whether some lines' terms have ended, read for them all at once, answers as each line asked alone
 * (docs/design.md PAY-29, SVC-5): a lapsed membership's line and one in good standing, a live and an
 * expired item's line and a donation's, together on one invoice of lines of several types and each type
 * alone.
 */
final class EndedAmongTest extends RecurringItemsTestCase
{
    public function test_lines_read_together_answer_as_each_line_asked_alone(): void
    {
        $member = $this->member();
        $good = $this->stored(Membership::class)->where('person_id', $member->id)->sole();
        $this->assertInstanceOf(Membership::class, $good);
        $lapsed = $this->fixture->lapsed();
        $tote = $this->items->term($this->items->item(monthly: 900, numbered: false), ItemPriceTerm::Monthly);
        $live = $this->holdings->brought($member, $tote, null, 20);
        $expired = $this->holdings->brought($member, $tote, null, -29);
        $donation = $this->holdings->brought($member, $this->items->term($this->items->donation(monthly: 500), ItemPriceTerm::Monthly), null, 20);
        $reader = $this->app->make(RecurringItemReader::class);
        $today = $this->fixture->day(0);
        $this->assertSame([RecurringItemState::Active, RecurringItemState::Expired, RecurringItemState::Active], [$reader->view($live)->stateOn($today), $reader->view($expired)->stateOn($today), $reader->view($donation)->stateOn($today)]);

        $lines = $this->linesOf($this->invoiceOf($member, [
            [InvoiceLineType::MembershipTerm, $lapsed->public_id, -29, 0],
            [InvoiceLineType::MembershipTerm, $good->public_id, 21, 50],
            [InvoiceLineType::ItemTerm, $live->public_id, 21, 50],
            [InvoiceLineType::ItemTerm, $expired->public_id, -28, 1],
            [InvoiceLineType::Donation, $donation->public_id, 21, 50],
            [InvoiceLineType::Fee, $tote->public_id, null, null],
        ]));
        $ended = $this->app->make(EndedTerms::class);
        $alone = [];
        foreach ($lines as $line) {
            $alone[$line->id] = $ended->hasEnded($line);
        }

        $this->assertSame([true, false, false, true, false, false], array_values($alone), 'Asked alone, the lapsed term and the expired item have ended.');
        $this->assertSame($alone, $ended->endedAmong($lines), 'Read together, every line answers as alone.');
        foreach ([InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm] as $type) {
            $ofType = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $line->type === $type));
            $this->assertSame(array_intersect_key($alone, array_flip(array_map(static fn (InvoiceLine $line): int => $line->id, $ofType))), $ended->endedAmong($ofType));
        }
        $this->assertSame([], $ended->endedAmong([]));
    }

    /**
     * An invoice of lines, each of a type, for a record, its days counted from today where it has days.
     *
     * @param  Person  $payer  Who pays.
     * @param  list<array{0: InvoiceLineType, 1: string, 2: ?int, 3: ?int}>  $lines  Each line's type, record and days.
     */
    private function invoiceOf(Person $payer, array $lines): Invoice
    {
        $priced = array_map(fn (array $line): PricedLine => new PricedLine(new DueItem($line[0], $line[1], 'A line', new Money(1000, self::CURRENCY), $line[2] === null || $line[3] === null ? null : new LineTerm($this->fixture->day($line[2]), $this->fixture->day($line[3])))), $lines);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, $priced, $this->fixture->day(-29)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
