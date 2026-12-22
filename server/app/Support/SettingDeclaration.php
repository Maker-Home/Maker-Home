<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Integrations\Capability;
use App\Enums\SettingType;

/**
 * One setting as a part declares it: its name, its type, its default, and whether it is a secret. A text
 * setting may say what its text names: the id of a plugin of one capability, or a destination at the
 * message transport another setting names, so a screen can show and offer the plugin's or the
 * destination's name. A structured setting whose value is a list of plain values may say their type, so a
 * screen can edit it a line to a value.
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
     * @param  ?Capability  $pluginCapability  For a text setting that holds a plugin's id, the capability
     *                                         of the plugins it may name; null for any other.
     * @param  ?string  $transportSetting  For a text setting that holds a destination, the name of the
     *                                     setting whose value is the id of the message transport the
     *                                     destination is at; null for any other.
     * @param  ?SettingType  $itemType  For a structured setting whose value is a list of plain values, the
     *                                  type of each, text or a whole number; null for any other.
     *
     * @throws \InvalidArgumentException When the name is not lowerCamelCase, the default is not of the
     *                                   declared type, or a setting that is not text names a plugin or a
     *                                   destination, or a list of plain values is declared on a
     *                                   setting that is not a structured list or of a type no plain
     *                                   value has.
     */
    public function __construct(
        public string $name,
        public SettingType $type,
        public string|int|bool|array $default,
        public bool $secret = false,
        public bool $keyed = false,
        public ?Capability $pluginCapability = null,
        public ?string $transportSetting = null,
        public ?SettingType $itemType = null,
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
        if (($pluginCapability !== null || $transportSetting !== null) && $type !== SettingType::Text) {
            throw new \InvalidArgumentException("Only a text setting names a plugin or a destination, and {$name} is {$type->value}.");
        }
        if ($pluginCapability !== null && $transportSetting !== null) {
            throw new \InvalidArgumentException("The setting {$name} names either a plugin or a destination, not both.");
        }
        if ($itemType !== null && ($type !== SettingType::Structured || $keyed || ! in_array($itemType, [SettingType::Text, SettingType::Integer], true))) {
            throw new \InvalidArgumentException("Only a structured setting that is no keyed object holds a list of text or of whole numbers, and {$name} is {$type->value}.");
        }
    }
}
