<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\PathRecordResolver;
use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Pricing\LineKindInPath;

/**
 * Resolves `lineKind` in a path (docs/design.md PAY-66): a kind of invoice line of the catalogue. Any
 * other value is not found.
 */
final readonly class LineKindPathResolver implements PathRecordResolver
{
    /**
     * The kind a value names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?LineKindInPath
    {
        $kind = InvoiceLineKind::tryFrom($value);

        return $kind === null ? null : new LineKindInPath($kind);
    }
}
