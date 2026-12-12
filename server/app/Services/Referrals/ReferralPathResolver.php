<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\PathRecordResolver;
use App\Models\Referrals\Referral;

/**
 * Resolves `referralId` in a path (docs/design.md SEC-10, REF-4): a referral, by its public id. Whether the
 * caller may reach it is the permission function's, asked next.
 */
final readonly class ReferralPathResolver implements PathRecordResolver
{
    /** The path parameter that names a referral. */
    public const string PARAMETER = 'referralId';

    /**
     * The referral an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Referral
    {
        return Referral::query()->where('public_id', $value)->first();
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
