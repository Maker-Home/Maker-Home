<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the plugin registry (docs/design.md INT-11, OPS-16): how long one plugin call may
 * take, and how long a fault is kept.
 */
final readonly class IntegrationSettings
{
    /** The seconds one call to a plugin may take before it is a fault of the kind `timedOut`. */
    public const string CALL_SECONDS = 'pluginCallSeconds';

    /** How many days a plugin's fault is kept. */
    public const string FAULT_KEEP_DAYS = 'pluginFaultKeepDays';

    /** The default limit on one call, in seconds. */
    public const int DEFAULT_CALL_SECONDS = 30;

    /** The default days a fault is kept. */
    public const int DEFAULT_FAULT_KEEP_DAYS = 30;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::CALL_SECONDS, SettingType::Integer, self::DEFAULT_CALL_SECONDS),
            new SettingDeclaration(self::FAULT_KEEP_DAYS, SettingType::Integer, self::DEFAULT_FAULT_KEEP_DAYS),
        ];
    }
}
