<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The type a setting is declared with (docs/design.md OPS-16), which decides what a value sent for it
 * must be.
 */
enum SettingType: string
{
    /** Text. */
    case Text = 'text';

    /** A whole number. */
    case Integer = 'integer';

    /** True or false. */
    case Boolean = 'boolean';

    /** An object or a list, changed in place with changeSetting. */
    case Structured = 'structured';
}
