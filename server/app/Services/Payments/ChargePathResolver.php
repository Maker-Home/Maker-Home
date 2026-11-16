<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PathRecordResolver;
use App\Models\Payments\Charge;

/**
 * Resolves `chargeId` in a path (docs/design.md SEC-10): a charge, by its public id. Whether the caller may
 * reach it, as its payer or by a relationship to the payer (PRM-15), is the permission function's, asked
 * next.
 */
final readonly class ChargePathResolver implements PathRecordResolver
{
    /**
     * The charge an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Charge
    {
        // A purchase's charge names no payer until its buyer is on record, and is nobody's charge to read
        // until then: it is answered as one that does not exist.
        return preg_match('/^[0-9A-Za-z]{22}$/', $value) === 1 ? Charge::query()->where('public_id', $value)->whereNotNull('person_id')->first() : null;
    }
}
