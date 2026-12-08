<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerAdjustment;
use App\ApiClient\LedgerAdjustmentType;
use App\ApiClient\LedgerInvoice;
use App\ApiClient\LedgerInvoiceLine;
use App\ApiClient\LedgerInvoicePayment;
use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerLineState;
use App\ApiClient\LedgerPriceChange;
use App\ApiClient\Money;
use App\Enums\Tone;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\MoneyWords;

/**
 * An invoice as the invoice document reads it (<x-invoice-document>, docs/design.md PAY-13): the words and
 * figures of a traditional invoice, worked out from the invoice's read alone, so the admin's page and the
 * member's say the same. The stamp: Void, Overdue for an invoice owed past its day, or where it stands
 * (Unpaid, Partially paid, Paid), in its tone. Bill to: the legal name the invoice keeps, or the payer's name
 * where the read does not give it. The balance due, with the line under it: due on its day, overdue since
 * it, paid in full on the last payment's day, nothing due, or voided on the day of its last void. Each line:
 * its words, its type, how its price was reached, its voids and amounts waived, and on a partly paid
 * invoice what is paid and owed of it; its period; its amount before tax, a line that gives back below
 * nothing with "Credit" under it. The totals: the lines' amounts, each tax by its name and rate summed over
 * the lines, the total, what voids and amounts waived took off, what was paid, what refunds gave back
 * where any, and the balance due, or what is credited to the account where the lines that give back come
 * to more than the rest. A void of a line that gives back puts back what that line took off, so it counts
 * against the other voids. Paid is the read's `paid`, what was received: the payments and the account
 * credit spent, which the payments received list with a row of its own.
 */
final readonly class InvoiceDocument
{
    /** A minus sign, which a figure taken off begins with. */
    private const string MINUS = "\u{2212}";

    /**
     * @param  LedgerInvoice  $invoice  The invoice as readInvoice gives it.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a moment's day is read.
     */
    public function __construct(public LedgerInvoice $invoice, private \DateTimeZone $zone) {}

    /**
     * The stamp's words: Void, Overdue, or where the invoice stands.
     */
    public function stamp(): string
    {
        if ($this->invoice->state === LedgerInvoiceState::Void) {
            return MoneyWords::invoiceState(LedgerInvoiceState::Void);
        }

        return $this->invoice->overdue ? 'Overdue' : MoneyWords::invoiceState($this->invoice->state);
    }

    /**
     * The stamp's tone, the same as the status of the page's head.
     */
    public function stampTone(): Tone
    {
        return MoneyWords::invoiceTone($this->invoice->state, $this->invoice->overdue && $this->invoice->state !== LedgerInvoiceState::Void);
    }

    /**
     * Who the invoice is billed to: the legal name it keeps, where the read gives it, and the payer's name otherwise.
     */
    public function billTo(): string
    {
        return $this->invoice->raisedFor->legalName ?? $this->invoice->payer->name;
    }

    /**
     * The balance due: what is still owed.
     */
    public function balanceDue(): string
    {
        return MoneyWords::money($this->invoice->owed);
    }

    /**
     * The line under the balance due.
     */
    public function dueLine(): string
    {
        $invoice = $this->invoice;
        if ($invoice->state === LedgerInvoiceState::Void) {
            $voided = $this->lastVoid();

            return $voided === null ? 'Voided' : 'Voided on '.$this->day($voided->createdAt);
        }
        if ($invoice->owed->amount > 0) {
            return ($invoice->overdue ? 'Overdue since ' : 'Due ').MembershipWords::day($invoice->dueOn);
        }
        $last = $invoice->payments === [] ? null : $invoice->payments[array_key_last($invoice->payments)];

        return $invoice->state === LedgerInvoiceState::Paid && $last !== null ? 'Paid in full on '.MembershipWords::day($last->receivedOn) : 'Nothing due';
    }

    /**
     * The tone of the line under the balance due: danger while it is overdue, and none otherwise.
     */
    public function dueTone(): ?Tone
    {
        return $this->invoice->overdue && $this->invoice->owed->amount > 0 && $this->invoice->state !== LedgerInvoiceState::Void ? Tone::Danger : null;
    }

    /**
     * The invoice's lines, as the document draws each.
     *
     * @return list<array{line: LedgerInvoiceLine, words: string, details: list<string>, period: ?string, amount: string}>
     */
    public function lines(): array
    {
        return array_map(fn (LedgerInvoiceLine $line): array => [
            'line' => $line,
            'words' => $line->words,
            'details' => $this->details($line),
            'period' => $line->termStartsOn === null ? null : MembershipWords::day($line->termStartsOn).' to '.MembershipWords::day($line->termEndsOn),
            'amount' => self::signed($line->amount),
        ], $this->invoice->lines);
    }

    /**
     * The lines' amounts before tax, added up.
     */
    public function subtotal(): string
    {
        return self::signed($this->money(array_sum(array_map(static fn (LedgerInvoiceLine $line): int => $line->amount->amount, $this->invoice->lines))));
    }

    /**
     * Each tax by its name and rate, its amounts summed over the lines, in the order they first appear.
     *
     * @return list<array{label: string, amount: string}>
     */
    public function taxes(): array
    {
        /** @var array<string, list<int>> $taxes */
        $taxes = [];
        foreach ($this->invoice->lines as $line) {
            foreach ($line->taxes as $tax) {
                $taxes[$tax->name.' ('.self::percent($tax->rateMillionths).')'][] = $tax->amount->amount;
            }
        }

        return array_map(fn (string $label, array $amounts): array => ['label' => $label, 'amount' => self::signed($this->money(array_sum($amounts)))], array_keys($taxes), array_values($taxes));
    }

    /**
     * The total: the lines with their taxes, those that give back taken off.
     */
    public function total(): string
    {
        return self::signed($this->invoice->total);
    }

    /**
     * What voids and amounts waived took off, Voided then Waived, each where there is any.
     *
     * @return list<array{label: string, amount: string}>
     */
    public function takenOff(): array
    {
        /** @var array<string, list<int>> $byType */
        $byType = [LedgerAdjustmentType::Void->value => [], LedgerAdjustmentType::Waive->value => []];
        foreach ($this->invoice->lines as $line) {
            foreach ($line->adjustments as $adjustment) {
                $type = $adjustment->type instanceof LedgerAdjustmentType ? $adjustment->type->value : $adjustment->type;
                $byType[$type][] = $line->total->amount < 0 ? -abs($adjustment->amount->amount) : abs($adjustment->amount->amount);
            }
        }
        $taken = [];
        foreach ($byType as $type => $amounts) {
            $amount = array_sum($amounts);
            if ($amount > 0) {
                $taken[] = ['label' => MoneyWords::adjustmentType(LedgerAdjustmentType::tryFrom($type) ?? $type), 'amount' => self::takenOffOf($this->money($amount))];
            }
        }

        return $taken;
    }

    /**
     * What was received for it, taken off: the payments and the account credit spent.
     */
    public function paid(): string
    {
        return self::takenOffOf($this->invoice->paid);
    }

    /**
     * The account credit spent on it, which the payments received list after the payments: what was
     * received beyond the payments; null where none was spent.
     */
    public function creditApplied(): ?string
    {
        $payments = $this->money(array_sum(array_map(static fn (LedgerInvoicePayment $payment): int => $payment->amount->amount, $this->invoice->payments)));
        $credit = MoneyAmount::less($this->invoice->paid, $payments);

        return $credit->amount > 0 ? MoneyWords::money($credit) : null;
    }

    /**
     * What refunds gave back of the lines, where any did; null where none did. It changes the balance by nothing.
     */
    public function refunded(): ?string
    {
        $refunded = array_sum(array_map(static fn (LedgerInvoiceLine $line): int => $line->refunded->amount, $this->invoice->lines));

        return $refunded > 0 ? MoneyWords::money($this->money($refunded)) : null;
    }

    /**
     * The last row of the totals: the balance due, or, where the lines that give back come to more than the
     * rest, what is credited to the account.
     *
     * @return array{label: string, amount: string}
     */
    public function closing(): array
    {
        $credited = $this->credited();

        return $credited > 0
            ? ['label' => 'Credited to your account', 'amount' => MoneyWords::money($this->money($credited))]
            : ['label' => 'Balance due', 'amount' => $this->balanceDue()];
    }

    /**
     * What the lines that give back come to beyond the rest, which is credited to the payer's account.
     */
    private function credited(): int
    {
        return max(0, MoneyAmount::less($this->money(0), $this->invoice->total)->amount);
    }

    /**
     * The lines under a line's words: its type, how its price was reached, its voids and amounts waived,
     * and on a partly paid invoice what is paid and owed of it.
     *
     * @param  LedgerInvoiceLine  $line  The line.
     * @return list<string>
     */
    private function details(LedgerInvoiceLine $line): array
    {
        $gives = $line->type === InvoiceLineType::PlanChangeCredit || $line->state === LedgerLineState::Credit;
        $details = [$gives ? 'Credit' : MoneyWords::lineType($line->type)];
        if ($line->priceChanges !== []) {
            $changes = array_sum(array_map(static fn (LedgerPriceChange $change): int => $change->amount->amount, $line->priceChanges));
            $parts = ['List price '.MoneyWords::money(MoneyAmount::less($line->amount, $this->money($changes)))];
            foreach ($line->priceChanges as $change) {
                $parts[] = $change->reason.' '.($change->amount->amount < 0 ? self::takenOffOf($change->amount) : '+'.MoneyWords::money($change->amount));
            }
            $details[] = implode(', ', $parts);
        }
        foreach ($line->adjustments as $adjustment) {
            $details[] = MoneyWords::adjustmentType($adjustment->type).' '.MoneyWords::money($this->money(abs($adjustment->amount->amount))).' on '.$this->day($adjustment->createdAt).': '.$adjustment->reason;
        }
        if ($this->invoice->state === LedgerInvoiceState::PartPaid && $line->paid->amount > 0 && $line->owed->amount > 0) {
            $details[] = MoneyWords::money($line->paid).' paid, '.MoneyWords::money($line->owed).' owed';
        }

        return $details;
    }

    /**
     * The invoice's last void, the one that voided it; null where none is recorded.
     */
    private function lastVoid(): ?LedgerAdjustment
    {
        $last = null;
        foreach ($this->invoice->lines as $line) {
            foreach ($line->adjustments as $adjustment) {
                if ($adjustment->type === LedgerAdjustmentType::Void && ($last === null || $adjustment->createdAt > $last->createdAt)) {
                    $last = $adjustment;
                }
            }
        }

        return $last;
    }

    /**
     * The day a moment fell on in the organization's time zone, as a person reads it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private function day(\DateTimeImmutable $moment): string
    {
        return MembershipWords::day($moment->setTimezone($this->zone)->format('Y-m-d'));
    }

    /**
     * An amount in the invoice's currency.
     *
     * @param  int  $amount  The count of minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, $this->invoice->total->currency);
    }

    /**
     * An amount as the document writes it, below nothing with a minus sign.
     *
     * @param  Money  $money  The amount.
     */
    private static function signed(Money $money): string
    {
        return $money->amount < 0 ? self::MINUS.MoneyWords::money(MoneyAmount::less(new Money(0, $money->currency), $money)) : MoneyWords::money($money);
    }

    /**
     * An amount taken off: a minus sign before it, and nothing for none.
     *
     * @param  Money  $money  The amount, at or above nothing.
     */
    private static function takenOffOf(Money $money): string
    {
        return $money->amount === 0 ? MoneyWords::money($money) : self::MINUS.MoneyWords::money(new Money(abs($money->amount), $money->currency));
    }

    /**
     * A rate in millionths as a percentage with no trailing zeros: 60000 is `6%`, 75000 `7.5%`.
     *
     * @param  int  $millionths  The rate.
     */
    private static function percent(int $millionths): string
    {
        return rtrim(rtrim(sprintf('%.4f', $millionths / 10000), '0'), '.').'%';
    }
}
