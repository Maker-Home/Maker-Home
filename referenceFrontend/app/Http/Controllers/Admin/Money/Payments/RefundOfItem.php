<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\LedgerPaidLine;
use App\ApiClient\LedgerPayment;
use App\ApiClient\Money;
use App\ApiClient\QueueItemRefundNotMade;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * A refund made from an item of the treasurer's queue of payments with no member whose refund for a
 * canceled event was not made (docs/design.md EVT-8, PAY-10, QUE-2): the payment's own Refund and Record a
 * refund made outside, opened with the amount owed typed in and the item's lines, which the form sends as
 * the refund's lines so that no live registration's money of the same payment goes back. The person does not
 * choose the lines. The item gives what is owed on each line; it opens the form with those lines and their
 * amounts in the address's query ({@see query()}), the form carries them as hidden fields ({@see FIELD}), and
 * its save sends each line with its own amount, or, for less than all of it, takes the amount from the lines
 * in their order, each up to what is owed on it ({@see lines()}).
 */
final class RefundOfItem
{
    /** The query's field of the item's lines: what is owed on each, in minor units, by the line's id. */
    public const string LINES = 'lines';

    /** The form's hidden field of the item's lines: what is owed on each, in minor units, by the line's id. */
    public const string FIELD = 'itemLines';

    /**
     * The query that opens a payment's form from the item.
     *
     * @param  QueueItemRefundNotMade  $owed  The item's refund not made.
     * @return array{lines: array<string, int>}
     */
    public static function query(QueueItemRefundNotMade $owed): array
    {
        $lines = [];
        foreach ($owed->lines as $line) {
            $lines[$line->lineId] = $line->owed->amount;
        }

        return [self::LINES => $lines];
    }

    /**
     * What the form opened from the item holds: what is owed in all, and each of the item's lines with what
     * is owed on it, in the item's order; null where the address names no item's lines, names one the
     * payment did not pay, or an amount that is not above nothing, so the form is drawn as from the
     * payment's page.
     *
     * @param  Request  $request  The form's page, with the item's query.
     * @param  LedgerPayment  $payment  The payment.
     * @return ?array{owed: Money, lines: array<string, int>}
     */
    public static function of(Request $request, LedgerPayment $payment): ?array
    {
        $named = $request->query(self::LINES);
        if (! is_array($named) || $named === []) {
            return null;
        }
        $paid = array_map(static fn (LedgerPaidLine $line): string => $line->lineId, $payment->paidLines);
        $lines = [];
        foreach ($named as $lineId => $typed) {
            $amount = is_string($typed) ? FormInput::wholeNumberOf($typed) : null;
            if ($amount === null || $amount <= 0 || ! in_array((string) $lineId, $paid, true)) {
                return null;
            }
            $lines[(string) $lineId] = $amount;
        }

        return ['owed' => new Money(array_sum($lines), $payment->amount->currency), 'lines' => $lines];
    }

    /**
     * The item's lines the form was sent with, each with what is owed on it; empty for a form sent from the
     * payment's page.
     *
     * @param  Request  $request  The form.
     * @return array<string, int>
     */
    public static function sent(Request $request): array
    {
        $lines = [];
        foreach (FormInput::named($request, self::FIELD) as $lineId => $owed) {
            $amount = FormInput::wholeNumberOf($owed);
            if ($amount !== null && $amount > 0) {
                $lines[$lineId] = $amount;
            }
        }

        return $lines;
    }

    /**
     * The amount over the item's lines: each line with its own amount where it is all that is owed, and
     * otherwise taken from the lines in their order, each up to what is owed on it; null where it is more
     * than is owed.
     *
     * @param  int  $amount  What goes back, in minor units.
     * @param  array<string, int>  $lines  The item's lines, with what is owed on each.
     * @return ?list<array{lineId: string, amount: int}>
     */
    public static function lines(int $amount, array $lines): ?array
    {
        $parts = [];
        $rest = $amount;
        foreach ($lines as $lineId => $owed) {
            $back = min($owed, $rest);
            if ($back > 0) {
                $parts[] = ['lineId' => $lineId, 'amount' => $back];
                $rest -= $back;
            }
        }

        return $rest > 0 ? null : $parts;
    }

    /**
     * The amount over the item's lines the form was sent with, or the fault marked on the amount where it
     * is more than is owed; an empty list for a form sent from the payment's page, which names no item's lines.
     *
     * @param  Request  $request  The form.
     * @param  int  $amount  What goes back, in minor units.
     * @param  string  $currency  The currency it is typed in.
     * @return list<array{lineId: string, amount: int}>|string The lines, or the fault's words.
     */
    public static function spread(Request $request, int $amount, string $currency): array|string
    {
        $lines = self::sent($request);
        if ($lines === []) {
            return [];
        }

        return self::lines($amount, $lines) ?? 'At most '.MoneyWords::money(new Money(array_sum($lines), $currency)).', what is owed back for the canceled event.';
    }

    /**
     * The form's address again, from the item, after a save that was not sent or was refused, so it is
     * drawn again holding the item's lines.
     *
     * @param  Request  $request  The form.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  string  $route  The form page's route.
     * @param  string  $paymentId  The payment's id.
     */
    public static function backTo(Request $request, UrlGenerator $urls, string $route, string $paymentId): string
    {
        $lines = self::sent($request);

        return $lines === [] ? $urls->route($route, ['paymentId' => $paymentId]) : $urls->route($route, ['paymentId' => $paymentId, self::LINES => $lines]);
    }
}
