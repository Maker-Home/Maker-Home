<?php

declare(strict_types=1);

namespace App\Support\Accounting;

use App\Enums\Integrations\Capability;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The money settings of the accounting export (docs/design.md PAY-15): which accounting plugin the records
 * are posted to, the first day posted, and whether sales read in from a payment company are posted.
 */
final readonly class AccountingSettings
{
    /** The id of the accounting plugin records are posted to; empty posts nothing. */
    public const string PLUGIN = 'accountingExportPlugin';

    /** The first day posted, `Y-m-d` in the organization's time zone; empty posts nothing. */
    public const string FROM = 'accountingExportFrom';

    /** Whether a sale read in from a payment company's register or invoice is posted. */
    public const string OUTSIDE_SALES = 'accountingExportExternalSales';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLUGIN, SettingType::Text, '', pluginCapability: Capability::AccountingExporterInterface),
            new SettingDeclaration(self::FROM, SettingType::Text, ''),
            new SettingDeclaration(self::OUTSIDE_SALES, SettingType::Boolean, false),
        ];
    }

    /**
     * Whether a value is a day, `Y-m-d`, or empty.
     *
     * @param  string  $value  The value.
     */
    public static function isDayOrEmpty(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $day !== false && $day->format('Y-m-d') === $value;
    }
}
