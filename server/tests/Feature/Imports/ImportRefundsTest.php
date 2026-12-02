<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Integrations\ImportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Memberships\MembershipPeriod;
use App\Services\Imports\MoneyImport;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;

/**
 * The source's refunds brought as refunds of the payments they gave back of (docs/design.md R498, MIG-3,
 * PAY-14): each share brought once, marked as the import's, dated the source's day, telling nobody and
 * moving no day; a refund split over two payments brought on each with its own share; a share the source
 * changed since, or no longer gives, listed by the payer and left; the comparison's refund lines counting
 * both sides; and a dry run writing none.
 */
final class ImportRefundsTest extends ImportsTestCase
{
    public function test_a_refund_is_brought_once_marked_dated_the_sources_day_telling_nobody_and_moving_no_day(): void
    {
        $source = $this->moneySource();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $member = [self::personRecord('r1', 'Rue Sample'), self::membershipRecord('r1:level', 'r1', 'level', null, $this->day(20))];
        $this->held->hold($source->name(), ...$member, ...$this->paid('r1', 'inv-1', 'pay-1', 5000));
        $this->importFrom($source);
        $periods = fn (): array => $this->stored(MembershipPeriod::class)->orderBy('id')->get()->map(static fn (MembershipPeriod $period): array => $period->getAttributes())->all();
        [$before, $hooks, $jobs] = [$periods(), $this->rows('hook_outbox'), $this->rows('jobs')];

        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$member, ...$this->paid('r1', 'inv-1', 'pay-1', 5000, [['77', 1500, $this->day(-2)]]));
        $this->importFrom($source);
        $this->importFrom($source);

        $payment = $this->paymentOf($source, 'pay-1');
        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([MoneyImport::refundKey($source->id->value, '77', 'pay-1'), true, $this->day(-2), Ledger::GIVEN_BACK_AT_SOURCE, null], [$refund->reference, $refund->brought_by_import, $refund->given_back_on, $refund->reason, $refund->made_by_person_id]);
        $this->assertSame(1500, $this->app->make(LedgerReader::class)->refundTotal($refund));
        $this->assertSame([$before, $hooks, $jobs], [$periods(), $this->rows('hook_outbox'), $this->rows('jobs')], 'No day moves, no hook is written and nobody is told.');
    }

    public function test_one_refund_over_two_payments_gives_each_its_own_share(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('s1', 'Sage Sample'), ...[
            ...$this->paid('s1', 'inv-a', 'pay-a', 4000, [['88', 4000, $this->day(-1)]]),
            ...$this->paid('s1', 'inv-b', 'pay-b', 3000, [['88', 2000, $this->day(-1)]]),
        ]);

        $this->importFrom($source);

        $reader = $this->app->make(LedgerReader::class);
        foreach (['pay-a' => 4000, 'pay-b' => 2000] as $paymentId => $share) {
            $refund = $this->stored(Refund::class)->where('reference', MoneyImport::refundKey($source->id->value, '88', $paymentId))->sole();
            $this->assertSame([$this->paymentOf($source, $paymentId)->id, $share], [$refund->payment_id, $reader->refundTotal($refund)]);
        }
    }

    public function test_a_share_the_source_changed_or_no_longer_gives_is_listed_and_left_and_the_lines_count_both_sides(): void
    {
        $source = $this->moneySource();
        $person = self::personRecord('t1', 'Thyme Sample');
        $this->held->hold($source->name(), $person, ...$this->paid('t1', 'inv-1', 'pay-1', 5000, [['91', 1000, $this->day(-3)]]), ...$this->paid('t1', 'inv-2', 'pay-2', 2000, [['92', 500, $this->day(-3)]]));
        $first = $this->importFrom($source);

        $this->assertContains([MoneyImport::REFUNDED, 2, 2], $this->comparison($first));
        $this->assertContains([MoneyImport::REFUNDED_TOTAL, 1500, 1500], $this->comparison($first));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $person, ...$this->paid('t1', 'inv-1', 'pay-1', 5000, [['91', 1200, $this->day(-3)]]), ...$this->paid('t1', 'inv-2', 'pay-2', 2000));
        $second = $this->importFrom($source);

        $payer = $this->paymentOf($source, 'pay-1')->payer_person_id;
        $refunds = array_values(array_filter($this->differencesOf($second), static fn (array $line): bool => $line[0] === MoneyImport::REFUNDS_TYPE));
        $this->assertEqualsCanonicalizing([
            [MoneyImport::REFUNDS_TYPE, '91', 'The source changed what this refund gave back of a payment after it was brought. A row of the ledger is never changed, so it is left as it was imported: correct it here manually.', $payer],
            [MoneyImport::REFUNDS_TYPE, '92', 'The source no longer gives this refund of a payment brought here. A row of the ledger is never changed, so it is left as it was imported: correct it here manually.', $payer],
        ], $refunds);
        $this->assertSame(1000, $this->app->make(LedgerReader::class)->refundTotal($this->stored(Refund::class)->where('reference', MoneyImport::refundKey($source->id->value, '91', 'pay-1'))->sole()), 'The share brought is left as it was.');
        $this->assertContains([MoneyImport::REFUNDED_TOTAL, 1200, 1500], $this->comparison($second));
    }

    public function test_a_refund_the_source_gives_no_day_for_is_listed_and_its_payment_still_comes(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('v1', 'Violet Sample'), ...$this->paid('v1', 'inv-1', 'pay-1', 5000, [['96', 800, null]]));

        $run = $this->importFrom($source);

        $payment = $this->paymentOf($source, 'pay-1');
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $payment->id)->count());
        $this->assertContains([MoneyImport::REFUNDS_TYPE, '96', 'The source gives no day or no amount for this refund of a payment, so it is not brought: record it here manually.', $payment->payer_person_id], $this->differencesOf($run), 'The payment comes, and the share is listed for the treasurer.');
    }

    public function test_a_dry_run_brings_no_refund(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('u1', 'Umber Sample'), ...$this->paid('u1', 'inv-1', 'pay-1', 5000, [['95', 700, $this->day(-1)]]));
        $refunds = $this->rows('refunds');

        $run = $this->importFrom($source, true);

        $this->assertSame($refunds, $this->rows('refunds'));
        $this->assertContains([MoneyImport::REFUNDED_TOTAL, 700, 700], $this->comparison($run), 'It says what a real run would bring.');
    }

    /**
     * A source of the test's own that reads people, memberships, invoices and payments.
     */
    private function moneySource(): InstalledPlugin
    {
        return $this->source(['readsInvoices', 'readsPayments']);
    }

    /**
     * An invoice of one fee and the payment of it in full, as a source holds them, the payment with the
     * refunds that gave back part of it.
     *
     * @param  string  $personRef  The source's id for the payer.
     * @param  string  $invoiceId  The source's id for the invoice.
     * @param  string  $paymentId  The source's id for the payment.
     * @param  int  $amount  What both come to.
     * @param  list<array{0: string, 1: int, 2: ?string}>  $refunds  Each refund: its id, what it gave back of this payment and its day, or none.
     * @return list<ImportedRecord>
     */
    private function paid(string $personRef, string $invoiceId, string $paymentId, int $amount, array $refunds = []): array
    {
        $payment = [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::AMOUNT => $amount,
            ImportFields::RECEIVED_ON => $this->day(-10),
            ImportFields::PAYMENT_METHOD => 'plugin',
            ImportFields::paysField(0) => $invoiceId,
        ];
        foreach ($refunds as $index => [$id, $given, $day]) {
            $payment[ImportFields::refundField($index, ImportFields::REFUND_ID)] = $id;
            $payment[ImportFields::refundField($index, ImportFields::REFUND_AMOUNT)] = $given;
            $payment[ImportFields::refundField($index, ImportFields::REFUND_GIVEN_BACK_ON)] = $day;
        }
        if ($refunds !== []) {
            $payment[ImportFields::REFUNDED_AMOUNT] = array_sum(array_map(static fn (array $refund): int => $refund[1], $refunds));
        }

        return [
            new ImportedRecord(ImportType::Invoices, $invoiceId, [
                ImportFields::PERSON_REFERENCE => $personRef,
                ImportFields::RAISED_ON => $this->day(-10),
                ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Cubby',
                ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => $amount,
                ImportFields::lineField(0, ImportFields::LINE_TYPE) => InvoiceLineType::Fee->value,
            ]),
            new ImportedRecord(ImportType::Payments, $paymentId, $payment),
        ];
    }

    /**
     * The payment brought for a source's payment.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $paymentId  The source's id for it.
     */
    private function paymentOf(InstalledPlugin $source, string $paymentId): Payment
    {
        return $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, $paymentId))->sole();
    }
}
