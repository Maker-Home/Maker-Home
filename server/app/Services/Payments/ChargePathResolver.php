<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PathRecordResolver;
use App\Models\Payments\Charge;

/**
 * Resolves `chargeId` in a path (docs/design.md SEC-10): a charge, by its public id. Whether the caller may
 * reach it, as its payer or by a relationship to the payer (PRM-15), is the permission function's, asked
 * next. A purchase's charge names no payer until its buyer is on record, so it is nobody's own, and only a
 * caller who holds the permission for every record reaches it: an admin reads it and settles it by hand.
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
        return preg_match('/^[0-9A-Za-z]{22}$/', $value) === 1 ? Charge::query()->where('public_id', $value)->first() : null;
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
