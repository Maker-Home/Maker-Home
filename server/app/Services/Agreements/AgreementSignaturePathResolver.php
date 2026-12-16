<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\PathRecordResolver;
use App\Models\Agreements\AgreementSignature;
use App\Support\PublicId;

/**
 * Resolves `agreementSignatureId` in a path (docs/design.md SEC-10, AGR-2): a signature, by its public id.
 * Whether the caller may reach it, as the person it is for or by a relationship to them (PRM-15), is the
 * permission function's, asked next.
 */
final readonly class AgreementSignaturePathResolver implements PathRecordResolver
{
    /**
     * The signature an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AgreementSignature
    {
        return PublicId::isWellFormed($value) ? AgreementSignature::query()->where('public_id', $value)->first() : null;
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
