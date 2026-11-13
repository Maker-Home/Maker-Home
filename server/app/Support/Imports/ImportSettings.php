<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the import (docs/design.md MIG-2, D175): which plan here an imported membership's plan
 * is. Plans are entered by hand by the treasurer, so the import never makes one; it reads this map, kept
 * by source, `{"<source's name>": {"<source's plan id>": "<plan's public id>"}}`. A membership on a plan
 * the map does not name is not placed.
 */
final readonly class ImportSettings
{
    /** The map of each source's plans to plans here. */
    public const string PLAN_MAP = 'importPlanMap';

    /**
     * The declarations: the map is empty until someone fills it.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::PLAN_MAP, SettingType::Structured, [])];
    }
}
