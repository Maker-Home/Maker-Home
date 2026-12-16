<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PathRecordResolver;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * Resolves `paymentMethodId` in a path (docs/design.md SEC-10): a person's saved method, by its public id,
 * under the person the path named before it. A method of another person, or one no longer saved, is
 * none. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class PaymentMethodPathResolver implements PathRecordResolver
{
    /**
     * The method an id names, of the person before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?PaymentMethod
    {
        $person = $resolvedBefore['personId'] ?? null;
        if (! $person instanceof Person || ! PublicId::isWellFormed($value)) {
            return null;
        }
        $method = PaymentMethod::query()->where('public_id', $value)->where('person_id', $person->id)->first();

        return $method !== null && $method->isLive() ? $method : null;
    }

    /**
     * The record it is a part of: it narrows to the `personId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'personId';
    }
}
