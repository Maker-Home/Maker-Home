<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of stored files (docs/design.md section 6.2, SEC-17): which storage provider new files go
 * to, and how long a call that moves a whole file may take.
 */
final readonly class FilesSettings
{
    /**
     * The id of the storage provider new files are kept at. Empty means the one storage provider in use,
     * when there is exactly one. A file already kept stays at the provider it was kept at.
     */
    public const string PROVIDER = 'filesStorageProvider';

    /**
     * The seconds putting one file at the storage provider, or opening one there, may take: a whole file
     * moves, so the limit of an ordinary provider call does not fit it.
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
            new SettingDeclaration(self::PROVIDER, SettingType::Text, ''),
            new SettingDeclaration(self::TRANSFER_SECONDS, SettingType::Integer, self::DEFAULT_TRANSFER_SECONDS),
        ];
    }
}
