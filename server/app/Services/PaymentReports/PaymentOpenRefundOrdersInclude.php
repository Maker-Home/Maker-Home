<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\KeptByFilter;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\PaymentInclude;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\Ledger\Payment;
use App\Services\Ledger\PayerVisibility;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The orders to give a payment's money back that are not settled, as an include of its read (API-25, PAY-10,
 * PAY-16): the first page of the list of orders kept to the payment and to the states not settled, the newest first,
 * ten to a page, which listRefundOrders goes on from with the same filters. The list names every payer's money, so
 * it is given only to a caller who sees the money of everyone, as the list is.
 */
final readonly class PaymentOpenRefundOrdersInclude implements GrantedToSome, KeptByFilter, RecordInclude
{
    /** How many orders the include holds. */
    public const int SIZE = 10;

    /** The states of an order not settled. */
    public const array OPEN = [
        PaymentReportsRefundState::AwaitingConfirmation,
        PaymentReportsRefundState::Ordered,
        PaymentReportsRefundState::Sending,
        PaymentReportsRefundState::Pending,
    ];

    /** The most statements a page is read in. */
    private const int STATEMENTS = 12;

    /**
     * @param  RefundOrderList  $list  The orders.
     * @param  RefundOrders  $orders  An order as read.
     * @param  PayerVisibility  $visibility  Whether the caller sees every payer's money.
     */
    public function __construct(
        private RefundOrderList $list,
        private RefundOrders $orders,
        private PayerVisibility $visibility,
    ) {}

    /**
     * Its name: openRefundOrders.
     */
    #[\Override]
    public function name(): PaymentInclude
    {
        return PaymentInclude::OpenRefundOrders;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyRefundOrderView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: whether the caller sees every payer's money is asked of the caller alone.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Whether the caller sees the money of everyone and holds the permission to view people, as the list asks.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $this->visibility->forEveryone($caller) === true;
    }

    /**
     * The page of orders, where each stands and what each gives back.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listRefundOrders';
    }

    /**
     * Ten: a payment has few orders not settled at once.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The list's filters that keep it to the record: the payment and the states not settled.
     *
     * @return non-empty-list<string>
     */
    #[\Override]
    public function getListFilters(): array
    {
        return ['paymentId', 'state'];
    }

    /**
     * The first page of the payment's orders not settled, with the list's total.
     *
     * @param  object  $record  The payment, a {@see Payment}.
     * @return Page<PaymentReportsRefundOrder>|Refusal
     *
     * @throws \LogicException When the record is not a payment.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Payment) {
            throw new \LogicException('The orders not settled are an include of a payment.');
        }
        $page = $this->list->page(self::OPEN, null, new PageRequest(null, self::SIZE, returnTotalSize: true), $record->public_id);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(PaymentReportsRefundOrder::of(...), $this->orders->views($page->items)));
    }
}
