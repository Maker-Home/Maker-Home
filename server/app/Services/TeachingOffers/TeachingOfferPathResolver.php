<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\PathRecordResolver;
use App\Models\TeachingOffers\TeachingOffer;

/**
 * Resolves `teachingOfferId` in a path to its offer to teach (docs/design.md SEC-10): one the caller may
 * not reach is then answered as one that names nothing.
 */
final readonly class TeachingOfferPathResolver implements PathRecordResolver
{
    /**
     * @param  TeachingOfferReader  $reader  The offers.
     */
    public function __construct(private TeachingOfferReader $reader) {}

    /**
     * The offer an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?TeachingOffer
    {
        return $this->reader->find($value);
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
