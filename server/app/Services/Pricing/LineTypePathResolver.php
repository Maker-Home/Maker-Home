<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\PathRecordResolver;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Pricing\LineTypeInPath;

/**
 * Resolves `lineType` in a path (docs/design.md PAY-66): a type of invoice line of the catalogue. Any
 * other value is not found.
 */
final readonly class LineTypePathResolver implements PathRecordResolver
{
    /**
     * The type a value names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Not read: the session or the program a path names before it,
     *                                                 if any, is its own parameter's.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?LineTypeInPath
    {
        $type = InvoiceLineType::tryFrom($value);

        return $type === null ? null : new LineTypeInPath($type);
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
