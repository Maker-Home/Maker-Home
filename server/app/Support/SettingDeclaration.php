<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\SettingType;

/**
 * One setting as a part declares it: its name, its type, its default, and whether it is a secret.
 *
 * Nothing about the organization is ever a default (docs/design.md OPS-9): a name, an address or a plan
 * defaults to a plain placeholder or to nothing.
 */
final readonly class SettingDeclaration
{
    /** The shape every setting's name has, lowerCamelCase, a regular expression without its delimiters: the key a path names a setting by. */
    public const string NAME_PATTERN = '^[a-z][A-Za-z0-9]*$';

    /**
     * @param  string  $name  A lowerCamelCase name, unique across the system.
     * @param  SettingType  $type  Which getter reads it.
     * @param  string|int|bool|array<array-key, mixed>  $default  The value until one is stored.
     * @param  bool  $secret  Whether it is stored encrypted.
     * @param  bool  $keyed  Whether a structured value is an object keyed by name and never a list, so
     *                       that a default with no keys is answered `{}`, which PHP's `[]` cannot say.
     *
     * @throws \InvalidArgumentException When the name is not lowerCamelCase or the default is not of
     *                                   the declared type.
     */
    public function __construct(
        public string $name,
        public SettingType $type,
        public string|int|bool|array $default,
        public bool $secret = false,
        public bool $keyed = false,
    ) {
        if (preg_match('/'.self::NAME_PATTERN.'/', $name) !== 1) {
            throw new \InvalidArgumentException("A setting's name is lowerCamelCase.");
        }
        $fits = match ($type) {
            SettingType::Text => is_string($default),
            SettingType::Integer => is_int($default),
            SettingType::Boolean => is_bool($default),
            SettingType::Structured => is_array($default),
        };
        if (! $fits) {
            throw new \InvalidArgumentException("The default of the setting {$name} is not {$type->value}.");
        }
        if ($keyed && $type !== SettingType::Structured) {
            throw new \InvalidArgumentException("Only a structured setting is keyed, and {$name} is {$type->value}.");
        }
    }
}
