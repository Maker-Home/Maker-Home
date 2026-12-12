<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Models\People\ProfileField;

/**
 * Resolves `profileFieldKey` in a path (docs/design.md MEM-13): a field in use, by its key. A key of the
 * wrong shape, and the key of a retired field, are not found.
 */
final readonly class ProfileFieldPathResolver implements PathRecordResolver
{
    /** What a key is: a lower-case letter, then letters and digits. */
    public const string KEY_PATTERN = '^[a-z][A-Za-z0-9]{0,39}$';

    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 40;

    /**
     * @param  ProfileFields  $fields  The fields.
     */
    public function __construct(private ProfileFields $fields) {}

    /**
     * The field in use a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ProfileField
    {
        return preg_match('/'.self::KEY_PATTERN.'/', $value) === 1 ? $this->fields->find($value) : null;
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
