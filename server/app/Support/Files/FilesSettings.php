<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Integrations\Capability;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of stored files (docs/design.md section 6.2, SEC-17): which storage plugin new files go
 * to, and how long a call that moves a whole file may take.
 */
final readonly class FilesSettings
{
    /**
     * The id of the storage plugin new files are kept at. Empty means the one storage plugin in use,
     * when there is exactly one. A file already kept stays at the plugin it was kept at.
     */
    public const string PLUGIN = 'filesStoragePlugin';

    /**
     * The seconds putting one file at the storage plugin, or opening one there, may take: a whole file
     * moves, so the limit of an ordinary plugin call does not fit it.
     */
    public const string TRANSFER_SECONDS = 'fileTransferSeconds';

    /** The default seconds for moving one file: ten minutes. */
    public const int DEFAULT_TRANSFER_SECONDS = 600;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLUGIN, SettingType::Text, '', pluginCapability: Capability::StorageInterface),
            new SettingDeclaration(self::TRANSFER_SECONDS, SettingType::Integer, self::DEFAULT_TRANSFER_SECONDS),
        ];
    }
}
