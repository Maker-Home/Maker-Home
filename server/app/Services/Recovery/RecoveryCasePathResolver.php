<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\PathRecordResolver;
use App\Models\Recovery\RecoveryCase;

/**
 * Resolves `recoveryCaseId` in a path (docs/design.md SEC-10): a case of a failed payment, by its public
 * id. Whether the caller may reach it, as its payer, by a relationship to the payer, or by the link's
 * token issued for it (PRM-15, SEC-32), is the permission function's, asked next.
 */
final readonly class RecoveryCasePathResolver implements PathRecordResolver
{
    /**
     * @param  RecoveryReader  $reader  Finds the case.
     */
    public function __construct(private RecoveryReader $reader) {}

    /**
     * The case an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?RecoveryCase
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
