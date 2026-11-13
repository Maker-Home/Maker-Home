<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The type a setting is declared with, which decides the one getter that reads it.
 */
enum SettingType: string
{
    case Text = 'text';
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Structured = 'structured';
}
