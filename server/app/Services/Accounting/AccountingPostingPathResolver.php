<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Contracts\PathRecordResolver;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\PublicId;

/**
 * Resolves `postingId` in a path (docs/design.md SEC-10, PAY-15): a posting to the books, by its id.
 */
final readonly class AccountingPostingPathResolver implements PathRecordResolver
{
    /**
     * @param  AccountingPostings  $postings  The postings.
     */
    public function __construct(private AccountingPostings $postings) {}

    /**
     * The posting an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AccountingPostingRow
    {
        return PublicId::isWellFormed($value) ? $this->postings->find($value) : null;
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
