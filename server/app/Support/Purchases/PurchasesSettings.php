<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of purchases (docs/design.md SEC-13, PAY-2): how many purchases one email and one caller's
 * address may hold open at once, and how long what was typed for a purchase is kept past its end.
 */
final readonly class PurchasesSettings
{
    /** How many purchases one email typed may hold open at once. */
    public const string OPEN_PER_EMAIL = 'openPurchasesPerEmail';

    /** How many purchases one caller's address may hold open at once. */
    public const string OPEN_PER_ADDRESS = 'openPurchasesPerAddress';

    /** The seconds what was typed for a purchase is kept after it stops being payable, unless a charge for it is still not settled. */
    public const string DETAILS_KEPT_SECONDS = 'purchaseDetailsKeptSeconds';

    /** The default number of open purchases for one email. */
    public const int DEFAULT_OPEN_PER_EMAIL = 3;

    /** The default number of open purchases for one address. */
    public const int DEFAULT_OPEN_PER_ADDRESS = 10;

    /** The default seconds what was typed is kept: a day. */
    public const int DEFAULT_DETAILS_KEPT_SECONDS = 86400;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::OPEN_PER_EMAIL, SettingType::Integer, self::DEFAULT_OPEN_PER_EMAIL),
            new SettingDeclaration(self::OPEN_PER_ADDRESS, SettingType::Integer, self::DEFAULT_OPEN_PER_ADDRESS),
            new SettingDeclaration(self::DETAILS_KEPT_SECONDS, SettingType::Integer, self::DEFAULT_DETAILS_KEPT_SECONDS),
        ];
    }
}
