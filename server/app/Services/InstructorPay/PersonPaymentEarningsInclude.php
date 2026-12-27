<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\InstructorPay\PersonPaymentInclude;
use App\Http\Resources\InstructorPay\PersonEarningList;
use App\Models\InstructorPay\PersonPayment;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The lines a person payment covers as an include of its read (API-25, INS-6): the first page of the list of the
 * approved lines of earnings it covers in full, the oldest first, fifty to a page, which listPersonPaymentEarnings
 * goes on from. Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class PersonPaymentEarningsInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 12;

    /**
     * @param  PersonPaymentResources  $payments  The payments' lines.
     */
    public function __construct(
        private PersonPaymentResources $payments,
    ) {}

    /**
     * One page of the person payment's lines of earnings, the oldest first.
     *
     * @return PersonEarningList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PersonPayment $payment, PageRequest $page): PersonEarningList|Refusal
    {
        $found = $this->payments->earningsPage($payment, $page);

        return $found instanceof Refusal ? $found : new PersonEarningList($found->items, $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: earnings.
     */
    #[\Override]
    public function name(): PersonPaymentInclude
    {
        return PersonPaymentInclude::Earnings;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPersonPaymentView, Permission::MoneyPersonPaymentMineView];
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
     * None: its list names no class of the person but what the payment's read already asks.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page of the payment's lines, the lines of earnings they name, and what each of those names. Two more count the list's total.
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
        return 'listPersonPaymentEarnings';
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
     * The first page of the person payment's lines of earnings, with the list's total.
     *
     * @param  object  $record  The person payment, a {@see PersonPayment}.
     *
     * @throws \LogicException When the record is not a person payment.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): PersonEarningList|Refusal
    {
        if (! $record instanceof PersonPayment) {
            throw new \LogicException('The lines of earnings are an include of a person payment.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
