<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Payments\ChargeInclude;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsChargeLine;
use App\Models\Payments\Charge;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A charge's lines as an include of its read (API-25, PAY-16): the first page of the list of what it pays of each
 * invoice line, in order, 50 to a page, which listChargeLines goes on from. Both build their page here, so a page
 * and its cursor are the same wherever they are read.
 */
final readonly class ChargeLinesInclude implements RecordInclude
{
    /** The most statements a page is read in. */
    private const int STATEMENTS = 10;

    /**
     * @param  PaymentsReader  $reader  The charge with what it pays.
     * @param  CursorPager  $pager  Pages the lines.
     */
    public function __construct(
        private PaymentsReader $reader,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the charge's lines, in order.
     *
     * @return Page<PaymentsChargeLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Charge $charge, PageRequest $page): Page|Refusal
    {
        $lines = array_map(static fn (array $line): PaymentsChargeLine => new PaymentsChargeLine($line['invoiceId'], $line['lineId'], new Money($line['amount'], $charge->currency)), $this->reader->chargeView($charge)->lines);

        return $this->pager->slice($lines, $page, static fn (PaymentsChargeLine $line): string => $line->lineId->value, boundTo: 'chargeLines:'.$charge->public_id);
    }

    /**
     * Its name: lines.
     */
    #[\Override]
    public function name(): ChargeInclude
    {
        return ChargeInclude::Lines;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyChargeView, Permission::MoneyChargeMineView];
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
     * The statements that read the charge with what it pays.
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
        return 'listChargeLines';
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
     * The first page of the charge's lines, with the list's total.
     *
     * @param  object  $record  The charge, a {@see Charge}.
     * @return Page<PaymentsChargeLine>|Refusal
     *
     * @throws \LogicException When the record is not a charge.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Charge) {
            throw new \LogicException('The lines are an include of a charge.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
