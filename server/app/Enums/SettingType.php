<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The type a setting is declared with (docs/design.md OPS-16), which decides the one getter that reads it
 * and what a value sent for it must be. A structured value is an object or a list, changed in place with
 * patchSetting.
 */
enum SettingType: string
{
    case Text = 'text';
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Structured = 'structured';
}
