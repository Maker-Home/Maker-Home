<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The setting of buying an item with a card entered (docs/design.md POR-20, PAY-18): how long a purchase of
 * an item stays payable once it is started.
 */
final readonly class ItemPurchaseSettings
{
    /** The seconds a purchase of an item stays payable once it is started. */
    public const string PURCHASE_SECONDS = 'itemPurchaseSeconds';

    /** The seconds until the setting is changed: two hours. */
    public const int DEFAULT_PURCHASE_SECONDS = 7200;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PURCHASE_SECONDS, SettingType::Integer, self::DEFAULT_PURCHASE_SECONDS),
        ];
    }
}
