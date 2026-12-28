<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Enums\Integrations\Capability;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the backups (OPS-3, OPS-34, OPS-36): which destination they go to, when the last
 * good one is stale, and how long storing a backup or giving one back may take. Which backups the
 * destination keeps is its own rule.
 */
final readonly class BackupSettings
{
    /**
     * The name of the backup destination plugin backups go to. Empty means the one destination that is
     * not off, when there is exactly one.
     */
    public const string DESTINATION = 'backupDestinationPlugin';

    /** The hours after which the last good backup is stale, which is a system fault. */
    public const string STALE_AFTER_HOURS = 'backupStaleAfterHours';

    /**
     * The seconds storing one backup at the destination, or giving one back, may take: a whole backup
     * moves, so the limit of an ordinary plugin call does not fit it (OPS-34, INT-11).
     */
    public const string TRANSFER_SECONDS = 'backupTransferSeconds';

    /** The default hours: a nightly backup missed once, with room for a slow one. */
    public const int DEFAULT_STALE_AFTER_HOURS = 36;

    /** The default seconds for storing or giving back one backup: an hour. */
    public const int DEFAULT_TRANSFER_SECONDS = 3600;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::DESTINATION, SettingType::Text, '', pluginCapability: Capability::BackupDestinationInterface),
            new SettingDeclaration(self::STALE_AFTER_HOURS, SettingType::Integer, self::DEFAULT_STALE_AFTER_HOURS),
            new SettingDeclaration(self::TRANSFER_SECONDS, SettingType::Integer, self::DEFAULT_TRANSFER_SECONDS),
        ];
    }
}
