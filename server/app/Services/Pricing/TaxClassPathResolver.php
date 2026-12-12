<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\PathRecordResolver;
use App\Support\Pricing\TaxClassInPath;

/**
 * Resolves `taxClassKey` in a path (docs/design.md PAY-66): a key of the right shape, with the class kept
 * under it where there is one, since a class is set by its key. A key of the wrong shape is not found.
 */
final readonly class TaxClassPathResolver implements PathRecordResolver
{
    /** What a key is: a lower-case letter, then letters and digits. It is run with `D`, so `$` is the end and never a line feed before it. */
    public const string KEY_PATTERN = '^[a-z][A-Za-z0-9]{0,39}$';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 40;

    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * The class a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?TaxClassInPath
    {
        return preg_match('/'.self::KEY_PATTERN.'/D', $value) === 1 ? new TaxClassInPath($value, $this->table->findClass($value)) : null;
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
