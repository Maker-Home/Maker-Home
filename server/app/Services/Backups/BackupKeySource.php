<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Backups\BackupKey;
use App\Support\Backups\BackupKeys;
use App\Support\Refusal;

/**
 * The backups' own keys (docs/design.md OPS-30, SEC-4, SEC-64): `MH_BACKUP_KEY`, which every backup is
 * made with, and `MH_BACKUP_KEY_PREVIOUS`, the retired ones a backup made before a replacement is read
 * with, both read in `config/backups.php` and nowhere else. A process without the key, or with one in the
 * wrong form, makes no backup and reads none: each one asked for fails, says why and is reported. Outside
 * development the server does not start that way (`BackupKeyRules`). The keys' text and bytes are never in
 * a message.
 */
final readonly class BackupKeySource
{
    /** What every refusal tells the developer. */
    private const string WHERE = 'The backups have keys of their own, given to the server in its environment.';

    /**
     * @param  ?string  $text  `MH_BACKUP_KEY`; null when it is not set.
     * @param  ?string  $previousText  `MH_BACKUP_KEY_PREVIOUS`; null when it is not set.
     */
    public function __construct(
        #[\SensitiveParameter] private ?string $text,
        #[\SensitiveParameter] private ?string $previousText = null,
    ) {}

    /**
     * The key new backups are made with.
     *
     * @return BackupKey|Refusal A refusal with code `unavailable` when it is not set or not a key.
     */
    public function key(): BackupKey|Refusal
    {
        $keys = $this->keys();

        return $keys instanceof Refusal ? $keys : $keys->current;
    }

    /**
     * Every key a backup may be read with.
     *
     * @return BackupKeys|Refusal A refusal with code `unavailable` when the key is not set, or either
     *                            variable is not in its form, or a retired key repeats a version.
     */
    public function keys(): BackupKeys|Refusal
    {
        if ($this->text === null || trim($this->text) === '') {
            return new Refusal(RefusalCode::Unavailable, 'MH_BACKUP_KEY is not set, so no backup can be encrypted or read.', self::WHERE);
        }
        try {
            return new BackupKeys(BackupKey::fromText($this->text), BackupKey::listFromText($this->previousText));
        } catch (\InvalidArgumentException $wrong) {
            return new Refusal(RefusalCode::Unavailable, $wrong->getMessage(), self::WHERE);
        }
    }
}
