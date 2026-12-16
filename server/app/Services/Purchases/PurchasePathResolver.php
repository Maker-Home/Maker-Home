<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\PathRecordResolver;
use App\Models\Purchases\Purchase;
use App\Support\PublicId;

/**
 * Resolves `purchaseId` in a path to its purchase (docs/design.md SEC-10). A purchase is read only with its
 * secret too, which its operation checks, so an id that names none and an id sent with the wrong secret are
 * one answer.
 */
final readonly class PurchasePathResolver implements PathRecordResolver
{
    /**
     * The purchase an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Purchase
    {
        return PublicId::isWellFormed($value) ? Purchase::query()->where('public_id', $value)->first() : null;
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
