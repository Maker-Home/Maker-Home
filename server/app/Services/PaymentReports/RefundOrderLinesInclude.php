<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\PaymentReports\RefundOrderInclude;
use App\Http\Resources\PaymentReports\PaymentReportsRefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * An order's lines as an include of its read (API-25, PAY-10): the first page of the list of what it gives back of
 * each line the payment paid, in the order the lines were named, 50 to a page, which listRefundOrderLines goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class RefundOrderLinesInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 4;

    /**
     * @param  RefundOrderList  $orders  The orders' lines.
     */
    public function __construct(
        private RefundOrderList $orders,
    ) {}

    /**
     * One page of the order's lines, in the order the lines were named.
     *
     * @return Page<PaymentReportsRefundLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RefundOrder $order, PageRequest $page): Page|Refusal
    {
        return $this->orders->linesPage($order, $page);
    }

    /**
     * Its name: lines.
     */
    #[\Override]
    public function name(): RefundOrderInclude
    {
        return RefundOrderInclude::Lines;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyRefundOrderView, Permission::MoneyRefundOrderMineView];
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
     * None of its own: the read of the record already asks what its list asks of the person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page of lines and the invoice lines they name. Two more count the list's total.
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
        return 'listRefundOrderLines';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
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
     * The first page of the order's lines, with the list's total.
     *
     * @param  object  $record  The order, a {@see RefundOrder}.
     * @return Page<PaymentReportsRefundLine>|Refusal
     *
     * @throws \LogicException When the record is not an order.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof RefundOrder) {
            throw new \LogicException('The lines are an include of an order.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
