<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Access\AccessCredentialType;
use Illuminate\Validation\Rule;

/**
 * The bounds of a piece of hardware's fields (docs/design.md D38, ACC-24), held by its input and by its
 * table.
 */
final readonly class HardwareFields
{
    /** The most characters a name has. */
    public const int NAME_LENGTH = 100;

    /** The field of the types of credential a piece reads. */
    public const string CREDENTIAL_TYPES = 'credentialTypes';

    /**
     * The rules of the types of credential a piece reads: a list of one type or more, each a value of the
     * catalogue, each once, so at most as many as the catalogue holds.
     *
     * @param  string  $presence  `required` where the field is sent always, `sometimes` where it may be left out.
     * @return array<string, list<mixed>>
     */
    public static function credentialTypesRules(string $presence): array
    {
        return [
            self::CREDENTIAL_TYPES => [$presence, 'list', 'min:1', 'max:'.count(AccessCredentialType::cases())],
            self::CREDENTIAL_TYPES.'.*' => [Rule::enum(AccessCredentialType::class), 'distinct'],
        ];
    }

    /**
     * The types of credential a checked input names.
     *
     * @param  ?array<mixed>  $validated  The field as it was checked: a list of values of the catalogue, or null where it was left out.
     * @return ?list<AccessCredentialType> Null where it was left out.
     */
    public static function credentialTypes(?array $validated): ?array
    {
        if ($validated === null) {
            return null;
        }

        return array_values(array_map(static fn (mixed $type): AccessCredentialType => AccessCredentialType::from(is_string($type) ? $type : ''), $validated));
    }
}
