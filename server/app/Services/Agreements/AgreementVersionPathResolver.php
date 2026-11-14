<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\PathRecordResolver;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementVersion;

/**
 * Resolves `agreementVersionNumber` in a path (docs/design.md AGR-1): a version of the agreement the path
 * named before it, by its number. A number of the wrong shape, or one the agreement has no version of, is
 * not found.
 */
final readonly class AgreementVersionPathResolver implements PathRecordResolver
{
    /** What a number is: a whole number from 1, written plainly. */
    public const string NUMBER_PATTERN = '^[1-9][0-9]{0,8}$';

    /**
     * @param  AgreementBook  $book  The agreements and their versions.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * The version a number names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The agreement, under `agreementKey`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AgreementVersion
    {
        $agreement = $resolvedBefore['agreementKey'] ?? null;
        if (! $agreement instanceof Agreement || preg_match('/'.self::NUMBER_PATTERN.'/', $value) !== 1) {
            return null;
        }

        return $this->book->findVersion($agreement, (int) $value);
    }
}
