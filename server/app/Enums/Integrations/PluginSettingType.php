<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Support\Integrations\SettingPicks;

/**
 * The type of a setting a plugin's manifest declares (docs/design.md INT-6).
 */
enum PluginSettingType: string
{
    /** Text. */
    case Text = 'text';

    /** A whole number. */
    case Integer = 'integer';

    /** A number, whole or not. */
    case Number = 'number';

    /** Yes or no. */
    case Boolean = 'boolean';

    /**
     * The address of an outside system that the plugin calls: an https address, checked when it is
     * saved and again at every call (SEC-65).
     */
    case Address = 'address';

    /**
     * One pick from a list the plugin reads from its outside system (INT-17): `{id, name}`, the outside
     * system's id and the name it shows. The manifest names the list.
     */
    case Choice = 'choice';

    /**
     * A pick for each entry of a list the core names (INT-17), such as the taxes: by the entry's key, an
     * object of the fields the manifest declares, each a pick from one of the plugin's lists or yes or no.
     */
    case ChoiceMap = 'choiceMap';

    /**
     * Whether a value sent in the API is of this type.
     *
     * A pick's and a map's shape is checked against the manifest by {@see SettingPicks}.
     *
     * @param  string|int|float|bool|array<array-key, mixed>  $value  The value, as the request carried it.
     */
    public function accepts(string|int|float|bool|array $value): bool
    {
        return match ($this) {
            self::Text, self::Address => is_string($value),
            self::Integer => is_int($value),
            self::Number => is_int($value) || is_float($value),
            self::Boolean => is_bool($value),
            self::Choice, self::ChoiceMap => is_array($value),
        };
    }

    /**
     * Whether its value is a pick or a map of picks, kept as an object rather than a plain value.
     */
    public function picks(): bool
    {
        return $this === self::Choice || $this === self::ChoiceMap;
    }
}
