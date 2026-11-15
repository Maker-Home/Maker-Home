<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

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
     * The address of a service of the system's own arrangement that the plugin calls, such as its search
     * engine: an http or https address whose host the environment names as one of the system's own,
     * checked when it is saved and again at every call (SEC-65).
     */
    case OwnServiceAddress = 'ownServiceAddress';

    /**
     * Whether a value sent in the API is of this type.
     *
     * @param  string|int|float|bool  $value  The value, as the request carried it.
     */
    public function accepts(string|int|float|bool $value): bool
    {
        return match ($this) {
            self::Text, self::Address, self::OwnServiceAddress => is_string($value),
            self::Integer => is_int($value),
            self::Number => is_int($value) || is_float($value),
            self::Boolean => is_bool($value),
        };
    }
}
