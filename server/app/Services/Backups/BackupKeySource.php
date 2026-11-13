<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Backups\BackupKey;
use App\Support\Refusal;

/**
 * The backups' own key, from `MH_BACKUP_KEY` (docs/design.md OPS-30, SEC-4), read in `config/backups.php`
 * and nowhere else. A process without it, or with it in the wrong form, starts and makes no backup: each
 * one asked for fails, says why and is reported. The key's text and bytes are never in a message.
 */
final readonly class BackupKeySource
{
    /**
     * @param  ?string  $text  `MH_BACKUP_KEY`; null when it is not set.
     */
    public function __construct(#[\SensitiveParameter] private ?string $text) {}

    /**
     * The key.
     *
     * @return BackupKey|Refusal A refusal with code `unavailable` when it is not set or not a key.
     */
    public function key(): BackupKey|Refusal
    {
        if ($this->text === null || trim($this->text) === '') {
            return new Refusal(RefusalCode::Unavailable, 'MH_BACKUP_KEY is not set, so no backup can be encrypted or read.', 'The backups have a key of their own, given to the server in its environment.');
        }
        try {
            return BackupKey::fromText($this->text);
        } catch (\InvalidArgumentException $wrong) {
            return new Refusal(RefusalCode::Unavailable, $wrong->getMessage(), 'The backups have a key of their own, given to the server in its environment.');
        }
    }
}
