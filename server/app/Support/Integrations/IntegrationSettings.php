<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the plugin registry (docs/design.md INT-11, OPS-16): how long one plugin call may
 * take, how long the access rules of one check may take together, and how long a fault is kept.
 */
final readonly class IntegrationSettings
{
    /** The seconds one call to a plugin may take before it is a fault of the type `timedOut`. */
    public const string CALL_SECONDS = 'pluginCallSeconds';

    /**
     * The seconds all the rules plugins add to one access check may take together, from the first rule
     * asked (docs/design.md ACC-2 step 8). It should stay below the seconds a reader waits for its answer,
     * so the rest of the check and the way back fit in what is left.
     */
    public const string ACCESS_RULES_SECONDS = 'accessRulesSeconds';

    /** How many days a plugin's fault is kept. */
    public const string FAULT_KEEP_DAYS = 'pluginFaultKeepDays';

    /** The default limit on one call, in seconds. */
    public const int DEFAULT_CALL_SECONDS = 30;

    /** The default time the rules of one access check may take together, in seconds. */
    public const int DEFAULT_ACCESS_RULES_SECONDS = 2;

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
            new SettingDeclaration(self::ACCESS_RULES_SECONDS, SettingType::Integer, self::DEFAULT_ACCESS_RULES_SECONDS),
            new SettingDeclaration(self::FAULT_KEEP_DAYS, SettingType::Integer, self::DEFAULT_FAULT_KEEP_DAYS),
        ];
    }
}
