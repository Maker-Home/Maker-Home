<?php

declare(strict_types=1);

namespace App\Support\Checkouts;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of checkouts (docs/design.md PAY-4, D137; decision 25 of the plan): which payment plugins
 * are offered first, in order.
 */
final readonly class CheckoutsSettings
{
    /**
     * The payment plugins offered first, as a list of their ids in order. A plugin on offer that the list
     * does not name comes after those it names, in name order; an id that names no plugin on offer is
     * passed over.
     */
    public const string PLUGIN_ORDER = 'checkoutPluginOrder';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLUGIN_ORDER, SettingType::Structured, []),
        ];
    }
}
