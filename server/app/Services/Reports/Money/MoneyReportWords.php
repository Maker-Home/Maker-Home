<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Services\Ledger\LedgerPeriods;
use App\Support\Ledger\LedgerMovement;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportRowValues;

/**
 * The words and sums the money reports share (REP-1): an account's name, a type of line,
 * a rate and a way of paying, as a person reads them, the order of the accounts, and money added up each
 * currency apart. A sale read in from a payment company outside this system (PAY-61) is named first by its
 * source and its channel: at a register, its price is "Sales at a register" and its tax "Tax collected at a
 * register"; on one of the company's own invoices (PAY-64), its price is "Invoices paid elsewhere" and its
 * tax "Tax collected on invoices elsewhere"; and its donation, of either, the account donations already
 * have. Each is kept apart from the ledger's own amounts of the same account.
 */
final class MoneyReportWords
{
    /** The words of the definition of an account, which each report of accounts shows. */
    public const string ACCOUNT = 'A type of line, for the price of its lines; a tax, by its name, for what was charged of it; or Credit, for money paid of no line, until it pays one. A sale taken at a payment company\'s own register and read in is counted under Sales at a register for its price, Tax collected at a register for its tax, and Donation for what of it was a donation. One paid on the payment company\'s own invoice is counted under Invoices paid elsewhere for its price, Tax collected on invoices elsewhere for its tax, and Donation for what of it was a donation.';

    /** The account of the price of the sales read in from a register. */
    public const string OUTSIDE_SALES = 'Sales at a register';

    /** The account of the tax of the sales read in from a register. */
    public const string OUTSIDE_TAX = 'Tax collected at a register';

    /** The account of the price of the sales read in that were paid on the payment company's own invoices. */
    public const string OUTSIDE_INVOICE_SALES = 'Invoices paid elsewhere';

    /** The account of the tax of the sales read in that were paid on the payment company's own invoices. */
    public const string OUTSIDE_INVOICE_TAX = 'Tax collected on invoices elsewhere';

    /** The words of the definition of what was received. */
    public const string RECEIVED = 'What a payment paid, counted on the day it was received: what it paid of a line under the line\'s type and its taxes, split between the price and each tax as a refund splits it, and what it paid of no line as Credit. Credit spent on a line later moves from Credit to the line\'s type and taxes on the day it was spent, a line that gives back moves to the line it pays on the day it pays it, and a void that gives credit back moves it from the line to Credit on the day of the void. A move is received under the one account and taken from what was received under the other, so it adds nothing to the whole. Credit given by hand is no money received and counts nothing until it is spent. A sale read in from a register or an invoice paid elsewhere counts on the day it was taken.';

    /** The words of the definition of what was refunded. */
    public const string REFUNDED = 'What a refund gave back, counted on the day it went back: of a line\'s price under the line\'s type, of each tax under the tax, as the refund split it, and what it took back of credit, or what neither could take, as Credit. Credit paid out to a payer is refunded of Credit, for the payout\'s amount, on the day the payout was confirmed. What was given back of a sale read in from a register or an invoice paid elsewhere counts on the day it went back.';

    /** The words of the definition of a net amount. */
    public const string NET = 'What was received less what was refunded. The net of the ledger\'s accounts of a month adds up to its payments less its refunds and its payouts of credit. The sales read in from a register and the invoices paid elsewhere are counted beside them, in their own accounts.';

    /**
     * An account's name: for a sale read in, its channel's own account of its price or of its tax, or the
     * type of its donation; otherwise the type of line, the tax's name, or Credit.
     *
     * @param  LedgerMovement  $movement  An amount of the account.
     */
    public static function account(LedgerMovement $movement): string
    {
        return match (true) {
            $movement->isOutsideInvoice() && $movement->isTax() => self::OUTSIDE_INVOICE_TAX,
            $movement->isOutsideInvoice() && $movement->type === null => self::OUTSIDE_INVOICE_SALES,
            $movement->isOutside() && $movement->isTax() => self::OUTSIDE_TAX,
            $movement->isOutside() && $movement->type === null => self::OUTSIDE_SALES,
            $movement->taxName !== null => $movement->taxName,
            $movement->type !== null => self::type($movement->type),
            default => LedgerPeriods::CREDIT_WORDS,
        };
    }

    /**
     * Where an account comes in the order of the accounts: the types of line in their order, each type's
     * amounts of the sales read in just after its own, then the sales read in at a register, then those of
     * invoices paid elsewhere, then the taxes by name, then the tax of the sales at a register, then that of
     * the invoices, then Credit. An amount of a sale read in never shares a place with one of the ledger,
     * and the price and the tax of one channel never share a place with the other's, so a report keeps them
     * apart. A donation of either channel is one account.
     *
     * @param  LedgerMovement  $movement  An amount of the account.
     * @return array{0: int, 1: string}
     */
    public static function accountOrder(LedgerMovement $movement): array
    {
        if ($movement->type !== null) {
            return [0, sprintf('%03d', (int) array_search($movement->type, InvoiceLineType::cases(), true)).($movement->isOutside() ? 'r' : '')];
        }
        if ($movement->isOutside()) {
            $channel = $movement->isOutsideInvoice() ? 'i' : '';

            return $movement->isTax() ? [2, $channel] : [0, '999'.$channel];
        }

        return $movement->taxName !== null ? [1, $movement->taxName] : [3, ''];
    }

    /**
     * The permission a row made of an amount asks beyond its report's own: the one that reads the sales
     * read in, for an amount of one of them, since no money report's own permission reads those; null for
     * an amount of the ledger. A report gives it as the row's ({@see ReportRowValues::$shownWith}), so a
     * reader without it is given no such row, and no total over one.
     *
     * @param  LedgerMovement  $movement  The amount.
     */
    public static function shownWith(LedgerMovement $movement): ?Permission
    {
        return $movement->isOutside() ? Permission::MoneyExternalSaleView : null;
    }

    /**
     * A type of line in words.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    public static function type(InvoiceLineType $type): string
    {
        return match ($type) {
            InvoiceLineType::MembershipTerm => 'Membership',
            InvoiceLineType::ItemTerm => 'Service',
            InvoiceLineType::ClassSeat => 'Class seat',
            InvoiceLineType::MaterialsFee => 'Materials fee',
            InvoiceLineType::Donation => 'Donation',
            InvoiceLineType::Fee => 'Fee',
            InvoiceLineType::PlanChangeCredit => 'Plan change credit',
            InvoiceLineType::PlanChangeCharge => 'Plan change charge',
        };
    }

    /**
     * A way of paying, or of paying credit out, in words.
     *
     * @param  LedgerPaymentMethod|LedgerExternalMethod  $method  The way.
     */
    public static function method(LedgerPaymentMethod|LedgerExternalMethod $method): string
    {
        return match ($method) {
            LedgerPaymentMethod::Plugin => 'Online',
            LedgerPaymentMethod::Cash, LedgerExternalMethod::Cash => 'Cash',
            LedgerPaymentMethod::Check, LedgerExternalMethod::Check => 'Check',
            LedgerPaymentMethod::Transfer, LedgerExternalMethod::Transfer => 'Transfer',
        };
    }

    /**
     * A rate in millionths, as a percentage: 75000 is 7.5%.
     *
     * @param  int  $millionths  The rate.
     */
    public static function rate(int $millionths): string
    {
        return rtrim(rtrim(number_format($millionths / 10000, 4, '.', ''), '0'), '.').'%';
    }

    /**
     * Amounts added together, or null for none. Every amount is in the organization's currency, and one
     * in another throws as a caller's mistake.
     *
     * @param  iterable<Money>  $amounts  The amounts.
     */
    public static function added(iterable $amounts): ?Money
    {
        $total = null;
        foreach ($amounts as $amount) {
            $total = $total === null ? $amount : $total->plus($amount);
        }

        return $total;
    }

    /**
     * The amounts in one currency added together, or null for none: a sale read in from a payment company
     * keeps the currency it was read in, and one in another than the organization's is listed with its own
     * and added to no total.
     *
     * @param  iterable<Money>  $amounts  The amounts.
     * @param  string  $currency  The organization's currency.
     */
    public static function addedIn(iterable $amounts, string $currency): ?Money
    {
        $total = null;
        foreach ($amounts as $amount) {
            if ($amount->currency === $currency) {
                $total = $total === null ? $amount : $total->plus($amount);
            }
        }

        return $total;
    }
}
