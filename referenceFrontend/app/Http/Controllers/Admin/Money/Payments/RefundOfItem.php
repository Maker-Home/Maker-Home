<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerPaidLine;
use App\ApiClient\LedgerPayment;
use App\ApiClient\Money;
use App\ApiClient\Refusal;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskRecordType;
use App\ApiClient\TaskRefundNotMade;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * A refund made from an item of the treasurer's task list of payments with no member whose refund for a
 * canceled session was not made (docs/design.md EVT-8, PAY-10, QUE-2): the payment's own Refund and Record a
 * refund made outside, opened with the amount owed typed in and the item's lines, which the form sends as
 * the refund's lines so that no live registration's money of the same payment goes back. The person does not
 * choose the lines. The item gives what is owed on each line; it opens the form with those lines and their
 * amounts in the address's query ({@see query()}), the form carries them as hidden fields ({@see FIELD}), and
 * its save sends each line with its own amount, or, for less than all of it, takes the amount from the lines
 * in their order, each up to what is owed on it ({@see lines()}). Since an address can be edited, the form's
 * page reads the payment's item again and keeps only the lines it names, each at no more than it says is
 * owed ({@see of()}). An order made from the item goes on to the order's page marked as from the task list
 * ({@see orderPage()}), so the order's page goes back to the task list ({@see backToTaskList()}).
 */
final class RefundOfItem
{
    /** The query's field of the item's lines: what is owed on each, in minor units, by the line's id. */
    public const string LINES = 'lines';

    /** The query's field that marks the order's page as opened from the task list, so it goes back there. */
    public const string FROM = 'from';

    /** The value of {@see FROM} for the task list. */
    public const string TASK_LIST = 'taskList';

    /** The notice where the address names the item's lines and none is still owed. */
    public const string GONE = 'This refund is no longer waiting. Check the payment before refunding.';

    /** How many of the task list's tasks one read asks for. */
    private const int PAGE = 100;

    /** The form's hidden field of the item's lines: what is owed on each, in minor units, by the line's id. */
    public const string FIELD = 'itemLines';

    /**
     * The query that opens a payment's form from the item.
     *
     * @param  TaskRefundNotMade  $owed  The item's refund not made.
     * @return array{lines: array<string, int>}
     */
    public static function query(TaskRefundNotMade $owed): array
    {
        $lines = [];
        foreach ($owed->lines as $line) {
            $lines[$line->lineId] = $line->owed->amount;
        }

        return [self::LINES => $lines];
    }

    /**
     * Whether the form's address names an item's lines, as a form opened from the item does: the form's
     * page then reads the item ({@see owedOf()}) before it draws.
     *
     * @param  Request  $request  The form's page.
     */
    public static function named(Request $request): bool
    {
        return $request->query->has(self::LINES);
    }

    /**
     * What the payment's item of the task list says is owed back, read from the task list's tasks, page by page;
     * null where the payment has no such item now, or the task list cannot be read.
     *
     * @param  ApiClient  $api  The API.
     * @param  string  $paymentId  The payment's id.
     */
    public static function owedOf(ApiClient $api, string $paymentId): ?TaskRefundNotMade
    {
        $cursor = null;
        do {
            $page = $api->listTasks(TaskListKey::PaymentsWithNoMember, cursor: $cursor, limit: self::PAGE);
            if ($page instanceof Refusal) {
                return null;
            }
            foreach ($page->items as $item) {
                if ($item->record->type === TaskRecordType::Payment && $item->record->id === $paymentId && $item->refundNotMade !== null) {
                    return $item->refundNotMade;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return null;
    }

    /**
     * What the form opened from the item holds: what is owed in all, and each line the item itself names
     * with what is owed on it, in the item's order. Of the address only the item's lines are kept, each at
     * no more than the item says is owed on it: a line the item does not name (a live registration's of
     * the same payment, another payment's) is dropped. Null where nothing is left, or the address names no
     * line, so the form is drawn as from the payment's page.
     *
     * @param  Request  $request  The form's page, with the item's query.
     * @param  LedgerPayment  $payment  The payment.
     * @param  ?TaskRefundNotMade  $owed  What the payment's item says is owed back; null where it has none.
     * @return ?array{owed: Money, lines: array<string, int>}
     */
    public static function of(Request $request, LedgerPayment $payment, ?TaskRefundNotMade $owed): ?array
    {
        $named = $request->query(self::LINES);
        if ($owed === null || ! is_array($named) || $named === []) {
            return null;
        }
        $paid = array_map(static fn (LedgerPaidLine $line): string => $line->lineId, $payment->paidLines);
        $lines = [];
        foreach ($owed->lines as $line) {
            $typed = $named[$line->lineId] ?? null;
            $amount = is_string($typed) ? FormInput::wholeNumberOf($typed) : null;
            if ($amount !== null && $amount > 0 && in_array($line->lineId, $paid, true)) {
                $lines[$line->lineId] = min($amount, $line->owed->amount);
            }
        }

        return $lines === [] ? null : ['owed' => new Money(array_sum($lines), $payment->amount->currency), 'lines' => $lines];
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

        return self::lines($amount, $lines) ?? 'At most '.MoneyWords::money(new Money(array_sum($lines), $currency)).', what is owed back for the canceled session.';
    }

    /**
     * The form's address again, from the item, after a save that was not sent or was refused, so it is
     * drawn again holding the item's lines, and keeping where the payment's page was opened from.
     *
     * @param  Request  $request  The form.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  string  $route  The form page's route.
     * @param  string  $paymentId  The payment's id.
     */
    public static function backTo(Request $request, UrlGenerator $urls, string $route, string $paymentId): string
    {
        $lines = self::sent($request);

        $kept = OpenedFrom::keptOrSent($request);

        return $lines === [] ? $urls->route($route, ['paymentId' => $paymentId, ...$kept]) : $urls->route($route, ['paymentId' => $paymentId, self::LINES => $lines, ...$kept]);
    }

    /**
     * The task list the item is on.
     *
     * @param  UrlGenerator  $urls  The task list's page.
     */
    public static function taskList(UrlGenerator $urls): string
    {
        return $urls->route('admin.taskLists.show', ['taskListKey' => TaskListKey::PaymentsWithNoMember->value]);
    }

    /**
     * The order's page an order goes on to: marked as from the task list where the form was sent from the
     * task list, as the request's Referer says ({@see RefererPage}), so the page goes back there; otherwise with
     * the payment's page, as it was opened, as its way back ({@see OpenedFrom::on()}), so no press leaves the
     * refund's form as the way back.
     *
     * @param  Request  $request  The form that ordered it.
     * @param  UrlGenerator  $urls  The order's page and the task list's.
     * @param  string  $refundOrderId  The order's id.
     * @param  string  $paymentId  The payment it gives back of.
     */
    public static function orderPage(Request $request, UrlGenerator $urls, string $refundOrderId, string $paymentId): string
    {
        $page = ['refundOrderId' => $refundOrderId];
        if (RefererPage::at($request, self::taskList($urls)) !== null) {
            return $urls->route('admin.refundOrders.show', [...$page, self::FROM => self::TASK_LIST]);
        }

        return OpenedFrom::on($request, $urls->route('admin.refundOrders.show', $page), $urls->route('admin.payments.show', ['paymentId' => $paymentId], false));
    }

    /**
     * Whether a press on the order's page was made on the page opened from the task list, as the request's
     * Referer says ({@see RefererPage}), so its answer goes back to the task list.
     *
     * @param  Request  $request  The press.
     * @param  UrlGenerator  $urls  The order's page.
     * @param  string  $refundOrderId  The order's id.
     */
    public static function backToTaskList(Request $request, UrlGenerator $urls, string $refundOrderId): bool
    {
        $from = RefererPage::at($request, $urls->route('admin.refundOrders.show', ['refundOrderId' => $refundOrderId]));
        parse_str((string) parse_url((string) $from, PHP_URL_QUERY), $query);

        return ($query[self::FROM] ?? null) === self::TASK_LIST;
    }
}
