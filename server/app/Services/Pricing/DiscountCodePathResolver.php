<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\PathRecordResolver;
use App\Models\Pricing\DiscountCode;

/**
 * Resolves `discountCodeId` in a path (docs/design.md SEC-10): a discount code, by its public id. Whether
 * the caller may reach it is the permission function's, asked next.
 */
final readonly class DiscountCodePathResolver implements PathRecordResolver
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     */
    public function __construct(private DiscountCodes $codes) {}

    /**
     * The code an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?DiscountCode
    {
        return $this->codes->find($value);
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
