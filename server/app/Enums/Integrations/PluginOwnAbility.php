<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\PluginStatus;

/**
 * The optional abilities any plugin may declare, whatever its capability (docs/design.md INT-4, R575).
 */
enum PluginOwnAbility: string implements PluginAbility
{
    /**
     * It gives a few short details of itself for its page, without a call to its outside system
     * ({@see PluginStatus}).
     */
    case ReportsStatus = 'reportsStatus';

    /**
     * It adds a check to the access decision ({@see AccessRule}, INT-10): its manifest gives the contract's
     * version as `accessRuleVersion`, and it may then name no capability.
     */
    case AddsAccessRule = 'addsAccessRule';

    /**
     * It is connected to its outside system by OAuth (INT-17, {@see OAuthConnector}): its page offers
     * Connect and Disconnect, and the core holds its lock around every call that may renew its tokens.
     */
    case ConnectsWithOAuth = 'connectsWithOAuth';

    /**
     * The PHP interface a plugin that declares it implements beside {@see PluginInterface}.
     *
     * @return class-string
     */
    public function interface(): string
    {
        return match ($this) {
            self::ReportsStatus => PluginStatus::class,
            self::AddsAccessRule => AccessRule::class,
            self::ConnectsWithOAuth => OAuthConnector::class,
        };
    }
}
