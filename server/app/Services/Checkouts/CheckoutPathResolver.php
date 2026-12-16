<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\PathRecordResolver;
use App\Models\Checkouts\Checkout;
use App\Support\PublicId;

/**
 * Resolves `checkoutId` in a path to its checkout (docs/design.md SEC-10). A checkout is read only with
 * its secret too, which its operation checks, so an id that names none and an id sent with the wrong
 * secret are one answer.
 */
final readonly class CheckoutPathResolver implements PathRecordResolver
{
    /**
     * The checkout an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Checkout
    {
        return PublicId::isWellFormed($value) ? Checkout::query()->where('public_id', $value)->first() : null;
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
