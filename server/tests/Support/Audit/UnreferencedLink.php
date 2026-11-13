<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Support\Audit\AuditReference;

/**
 * The link record with its references left undeclared: what the census and the save must both refuse.
 */
final class UnreferencedLink extends AuditedLink
{
    /**
     * No references declared.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [];
    }
}
