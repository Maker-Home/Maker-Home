<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\Includes\KeptByFilter;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Pricing\DiscountCodeInclude;
use App\Http\Resources\Pricing\DiscountCodeClaim;
use App\Http\Resources\Pricing\DiscountCodeClaimList;
use App\Models\Pricing\DiscountCode;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A discount code's claims that stand, as an include of its read (API-25, PAY-17): the first page of the list of
 * its claims kept to those not released, the newest first, ten to a page, each with the order that holds it and
 * whether it counts as a use, which listDiscountCodeClaims goes on from with the same filter. Both build their page
 * here, so a page and its cursor are the same wherever they are read.
 */
final readonly class DiscountCodeClaimsInclude implements KeptByFilter, RecordInclude
{
    /** How many claims the include holds. */
    public const int SIZE = 10;

    /** The most statements a page is read in. */
    private const int STATEMENTS = 6;

    /**
     * @param  DiscountRedemptions  $redemptions  The code's claims.
     */
    public function __construct(private DiscountRedemptions $redemptions) {}

    /**
     * One page of a code's claims, the newest first; or only one order's, or only those released or not.
     *
     * @param  ?string  $orderReference  The reference of the one order whose claims are wanted; null for every claim.
     * @param  ?bool  $released  Only the claims released, or only those that stand; null for both.
     * @return DiscountCodeClaimList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(DiscountCode $code, PageRequest $page, ?string $orderReference = null, ?bool $released = null): DiscountCodeClaimList|Refusal
    {
        $found = $this->redemptions->claimsPage($code, $orderReference, $page, $released);
        if ($found instanceof Refusal) {
            return $found;
        }
        $ids = $this->redemptions->publicIdsOf(array_map(static fn (array $each): object => $each['claim'], $found->items));

        return new DiscountCodeClaimList(
            array_map(static fn (array $each): DiscountCodeClaim => DiscountCodeClaim::of($each['claim'], $ids[$each['claim']->id], $each['counts']), $found->items),
            $found->nextCursor,
            $found->previousCursor,
            $found->totalSize,
            $found->totalSizeIsMore,
        );
    }

    /**
     * Its name: claims.
     */
    #[\Override]
    public function name(): DiscountCodeInclude
    {
        return DiscountCodeInclude::Claims;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyDiscountCodeClaimView];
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
     * None: a code is no person's record.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page of claims, whether each counts as a use, and the payers and codes they name. Two more count the
     * list's total.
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
        return 'listDiscountCodeClaims';
    }

    /**
     * Ten, as the code's page shows them.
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
     * The list's filter that keeps it to the claims that stand.
     *
     * @return non-empty-list<string>
     */
    #[\Override]
    public function getListFilters(): array
    {
        return ['released'];
    }

    /**
     * The first page of the code's claims that stand, with the list's total.
     *
     * @param  object  $record  The code, a {@see DiscountCode}.
     *
     * @throws \LogicException When the record is not a discount code.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): DiscountCodeClaimList|Refusal
    {
        if (! $record instanceof DiscountCode) {
            throw new \LogicException('The claims are an include of a discount code.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), released: false);
    }
}
