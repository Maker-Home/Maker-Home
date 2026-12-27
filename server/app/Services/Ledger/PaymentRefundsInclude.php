<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\PaymentInclude;
use App\Http\Resources\Ledger\LedgerRefund;
use App\Models\Ledger\Payment;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A payment's refunds as an include of its read (API-25, PAY-10): the first page of the list of each refund of it,
 * the oldest first, ten to a page, which listPaymentRefunds goes on from. Both build their page here, so a page and
 * its cursor are the same wherever they are read.
 */
final readonly class PaymentRefundsInclude implements RecordInclude
{
    /** How many refunds the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 12;

    /**
     * @param  LedgerReader  $reader  The payment as the ledger holds it.
     * @param  CursorPager  $pager  Pages the refunds.
     */
    public function __construct(
        private LedgerReader $reader,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the payment's refunds, the oldest first.
     *
     * @return Page<LedgerRefund>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Payment $payment, PageRequest $page): Page|Refusal
    {
        $view = $this->reader->paymentViews([$payment])[$payment->id];
        $refunds = array_map(static fn (array $refund): LedgerRefund => LedgerRefund::of($refund['refund'], $refund['amount'], $payment->currency, $refund['disputeId'], $view->payer->publicId()), $view->refunds);

        return $this->pager->slice($refunds, $page, static fn (LedgerRefund $refund): string => $refund->id->value, boundTo: 'paymentRefunds:'.$payment->public_id);
    }

    /**
     * Its name: refunds.
     */
    #[\Override]
    public function name(): PaymentInclude
    {
        return PaymentInclude::Refunds;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentView, Permission::MoneyPaymentMineView];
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
     * The statements that read the payment as the ledger holds it, its refunds with it.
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
        return 'listPaymentRefunds';
    }

    /**
     * Ten, as the payment's page shows them.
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
     * The first page of the payment's refunds, with the list's total.
     *
     * @param  object  $record  The payment, a {@see Payment}.
     * @return Page<LedgerRefund>|Refusal
     *
     * @throws \LogicException When the record is not a payment.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Payment) {
            throw new \LogicException('The refunds are an include of a payment.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
