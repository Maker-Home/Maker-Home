<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\PathRecordResolver;
use App\Models\Pricing\DiscountRedemption;

/**
 * Resolves `discountCodeClaimId` in a path (docs/design.md SEC-10): a claim of a discount code, by its
 * public id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class DiscountCodeClaimPathResolver implements PathRecordResolver
{
    /**
     * @param  DiscountRedemptions  $redemptions  The claims.
     */
    public function __construct(private DiscountRedemptions $redemptions) {}

    /**
     * The claim an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?DiscountRedemption
    {
        return $this->redemptions->findClaim($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
