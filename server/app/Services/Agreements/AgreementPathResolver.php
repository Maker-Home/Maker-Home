<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\PathRecordResolver;
use App\Models\Agreements\Agreement;

/**
 * Resolves `agreementKey` in a path (docs/design.md AGR-1): an agreement, by its key. A key of the wrong
 * shape is not found.
 */
final readonly class AgreementPathResolver implements PathRecordResolver
{
    /** What a key is: a lower-case letter, then letters and digits. */
    public const string KEY_PATTERN = '^[a-z][A-Za-z0-9]{0,39}$';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 40;

    /**
     * @param  AgreementBook  $book  The agreements.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * The agreement a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Agreement
    {
        return preg_match('/'.self::KEY_PATTERN.'/', $value) === 1 ? $this->book->find($value) : null;
    }
}
