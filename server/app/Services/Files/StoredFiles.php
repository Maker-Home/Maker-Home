<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Contracts\AuditedRecord;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StorageProvider;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ProviderWork;
use App\Jobs\Files\RemoveKeptFile;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Api\StandardRefusals;
use App\Support\Files\EncryptedFileWriter;
use App\Support\Files\FileIntake;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesQueue;
use App\Support\Files\FilesSettings;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDownload;
use App\Support\Integrations\InstalledProvider;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The one way a file is kept and opened (docs/design.md SEC-17, SEC-62, CNT-3, section 6.2; decision 51
 * of the plan). A file belongs to one record, of the kind its purpose names, and every call names that
 * record: a file asked for through any other record, or for another purpose, is not found, exactly as one
 * that does not exist. Who may reach the record is the permission function's to answer, in the operation
 * that calls here; nothing here serves a file from a path or lists one without its record.
 *
 * Keeping a file reads it once: its type is decided from its bytes, never from its name, and it is held
 * to its purpose's largest size ({@see FileIntake}); a file that fails is answered as {@see FileRefused}
 * and nothing of it is kept. A file whose purpose asks is encrypted as it is read, under a key of its own,
 * which is kept under the keyring on the file's record. It then goes to the storage provider the setting
 * `filesStorageProvider` names, or the one in use when it names none, under a random name, and its record
 * is written. A file is kept inside the transaction of the change it belongs to, and that transaction
 * rolling back removes it from the provider again, so no file stands without a record; only a process
 * killed between the two leaves one, under a name nothing records.
 *
 * A file is opened at the provider that keeps it, whatever the setting names now, in any state but off,
 * and is held to its size and fingerprint as it is read ({@see OpenedFile}). A download says it must not
 * be stored and is sent as an attachment ({@see StoredFileDownload}). Removing a file removes its record
 * in the change's transaction and pushes a job, in that same transaction, that removes it from the
 * provider once the change has committed.
 */
final readonly class StoredFiles implements PersonReferenceHolder
{
    /** The keyring's purpose for the files' own keys. */
    public const string KEY_PURPOSE = 'storedFileKeys';

    /**
     * @param  ProviderRegistry  $registry  The storage providers.
     * @param  SettingsReader  $settings  Which provider new files go to.
     * @param  ConnectionInterface  $database  The change's transaction.
     * @param  Keyring  $keyring  Keeps each file's own key.
     * @param  RandomSource  $random  Each file's key and name.
     * @param  FilePurposes  $purposes  What files are kept for.
     * @param  Dispatcher  $jobs  Pushes the removal at the provider.
     * @param  FilesQueue  $queue  The queue it goes on.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private SettingsReader $settings,
        private ConnectionInterface $database,
        private Keyring $keyring,
        private RandomSource $random,
        private FilePurposes $purposes,
        private Dispatcher $jobs,
        private FilesQueue $queue,
        private LoggerInterface $log,
    ) {}

    /**
     * The keyring's purpose for the files' own keys.
     */
    public static function keyPurpose(): KeyPurpose
    {
        return new KeyPurpose(self::KEY_PURPOSE, 1);
    }

    /**
     * Keep a file for a record, inside the transaction of the change it belongs to.
     *
     * @param  string  $purpose  What it is for, as its part declared it.
     * @param  Model&AuditedRecord  $owner  The record it belongs to, saved, of the kind the purpose names.
     * @param  \SplFileObject  $content  The file, read once from its start.
     * @return StoredFile|FileRefused|Refusal Refused for its type, its size or as empty, which the
     *                                        operation answers as `fileRefused`; a refusal with code
     *                                        `unavailable` when no storage provider can take it now.
     *
     * @throws \LogicException When the purpose is not declared, the record is not of its kind or not
     *                         saved, or no transaction is open.
     * @throws \RuntimeException When the file cannot be read or written locally.
     */
    public function keep(string $purpose, Model&AuditedRecord $owner, \SplFileObject $content): StoredFile|FileRefused|Refusal
    {
        $declared = $this->purposes->get($purpose);
        $ownerId = $this->ownerId($declared, $owner);
        $connection = $this->connection();
        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('A file is kept inside the transaction of the change it belongs to.');
        }
        $chosen = $this->chosenProvider();
        if ($chosen instanceof Refusal) {
            return $chosen;
        }
        [$provider, $storage] = $chosen;
        $key = $declared->encrypted ? $this->random->bytes(EncryptedFileWriter::KEY_BYTES) : null;
        $local = tempnam(sys_get_temp_dir(), 'mhStoredFile');
        if ($local === false) {
            throw new \RuntimeException('A temporary file could not be made for the file.');
        }
        try {
            $taken = FileIntake::take($content, $declared, $key, new \SplFileObject($local, 'wb'));
            if ($taken instanceof FileRefused) {
                $this->log->info('File refused', ['purpose' => $purpose, 'reason' => $taken->reason->value]);

                return $taken;
            }
            $hex = bin2hex($this->random->bytes(16));
            $entry = $storage->put(new StorageObject(substr($hex, 0, 2).'/'.substr($hex, 2, 2).'/'.$hex, new \SplFileObject($local, 'rb'), $taken->keptSizeBytes, $taken->keptSha256));
            if ($entry instanceof Refusal) {
                return $entry->code === RefusalCode::Unavailable ? $entry : $this->unavailable("The storage provider refused the file: {$entry->code->value}.");
            }
        } finally {
            @unlink($local);
        }
        $file = new StoredFile([
            'purpose' => $purpose,
            'owner_id' => $ownerId,
            'file_type' => $taken->type,
            'size_bytes' => $taken->sizeBytes,
            'sha256' => $taken->sha256,
            'provider_id' => $provider->recordId,
            'location' => $entry->location,
            'kept_size_bytes' => $entry->sizeBytes,
            'kept_sha256' => $entry->sha256,
            'encrypted_key' => $key === null ? null : $this->keyring->encrypt(self::keyPurpose(), $key),
        ]);
        $file->save();
        $recordId = (int) $provider->recordId;
        $connection->afterRollBack(function () use ($recordId, $entry): void {
            $this->removeKept($recordId, $entry);
        });
        $this->log->info('File kept', ['purpose' => $purpose, 'storedFileId' => $file->public_id, 'type' => $taken->type->value, 'sizeBytes' => $taken->sizeBytes]);

        return $file;
    }

    /**
     * The files a record has for a purpose, the oldest first.
     *
     * @param  string  $purpose  What they are for.
     * @param  Model&AuditedRecord  $owner  The record.
     * @return list<StoredFile>
     *
     * @throws \LogicException When the purpose is not declared or the record is not of its kind.
     */
    public function of(string $purpose, Model&AuditedRecord $owner): array
    {
        $ownerId = $this->ownerId($this->purposes->get($purpose), $owner);

        return array_values($this->holding($purpose, $ownerId)->orderBy('id')->get()->all());
    }

    /**
     * Open one of a record's files.
     *
     * @param  string  $purpose  What it is for.
     * @param  Model&AuditedRecord  $owner  The record it belongs to.
     * @param  string  $fileId  The file's id.
     * @return OpenedFile|Refusal A refusal with code `notFound` for a file that is not this record's for
     *                            this purpose, or is gone; `unavailable` when the provider that keeps it
     *                            cannot give it now.
     *
     * @throws \LogicException When the purpose is not declared or the record is not of its kind.
     */
    public function open(string $purpose, Model&AuditedRecord $owner, string $fileId): OpenedFile|Refusal
    {
        $file = $this->holding($purpose, $this->ownerId($this->purposes->get($purpose), $owner))->where('public_id', $fileId)->first();
        if ($file === null) {
            return StandardRefusals::notFound();
        }
        $storage = $this->keeping($file->provider_id, ProviderWork::Past);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $kept = $storage->open(new StorageEntry($file->location, $file->kept_size_bytes, $file->kept_sha256));
        if ($kept instanceof Refusal) {
            $this->log->warning('A stored file could not be opened', ['storedFileId' => $file->public_id, 'code' => $kept->code->value]);

            return $kept->code === RefusalCode::Unavailable ? $kept : $this->unavailable('The storage provider does not give the file back.');
        }
        $key = $file->encrypted_key === null ? null : $this->keyring->decrypt(self::keyPurpose(), $file->encrypted_key);

        return new OpenedFile($file->public_id, $file->file_type, $file->size_bytes, $file->sha256, $kept, $key);
    }

    /**
     * One of a record's files as an answer: an attachment that must not be stored.
     *
     * @param  string  $purpose  What it is for.
     * @param  Model&AuditedRecord  $owner  The record it belongs to.
     * @param  string  $fileId  The file's id.
     * @param  string  $name  The name it is saved under, without its extension.
     * @return StoredFileDownload|Refusal As {@see open()}.
     *
     * @throws \LogicException When the purpose is not declared or the record is not of its kind.
     */
    public function download(string $purpose, Model&AuditedRecord $owner, string $fileId, string $name): StoredFileDownload|Refusal
    {
        $opened = $this->open($purpose, $owner, $fileId);

        return $opened instanceof Refusal ? $opened : new StoredFileDownload($opened, $name);
    }

    /**
     * Remove one of a record's files, inside the transaction of the change: its record now, and the file
     * at its provider by a job once the change has committed.
     *
     * @param  string  $purpose  What it is for.
     * @param  Model&AuditedRecord  $owner  The record it belongs to.
     * @param  string  $fileId  The file's id.
     * @return true|Refusal A refusal with code `notFound` for a file that is not this record's for this
     *                      purpose.
     *
     * @throws \LogicException When the purpose is not declared or the record is not of its kind.
     */
    public function remove(string $purpose, Model&AuditedRecord $owner, string $fileId): true|Refusal
    {
        $file = $this->holding($purpose, $this->ownerId($this->purposes->get($purpose), $owner))->where('public_id', $fileId)->lockForUpdate()->first();
        if ($file === null) {
            return StandardRefusals::notFound();
        }
        $file->delete();
        $this->jobs->dispatch((new RemoveKeptFile($file->provider_id, $file->location, $file->kept_size_bytes, $file->kept_sha256))->onQueue($this->queue->name));

        return true;
    }

    /**
     * Remove a file from the provider that keeps it, where no record names it any more: after the record
     * was removed, or after the change that kept it rolled back. One already gone is removed.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  StorageEntry  $entry  Where it keeps the file.
     * @return true|Refusal A refusal with code `unavailable` when the provider cannot remove it now.
     */
    public function removeKept(int $providerRecordId, StorageEntry $entry): true|Refusal
    {
        $storage = $this->keeping($providerRecordId, ProviderWork::Past);
        $removed = $storage instanceof Refusal ? $storage : $storage->remove($entry);
        if ($removed instanceof Refusal && $removed->code === RefusalCode::NotFound) {
            return true;
        }
        if ($removed instanceof Refusal) {
            $this->log->warning('A file no record names could not be removed from its storage provider', ['providerRecordId' => $providerRecordId, 'code' => $removed->code->value]);

            return $removed->code === RefusalCode::Unavailable ? $removed : $this->unavailable('The storage provider refused to remove the file.');
        }
        $this->log->info('File removed from its storage provider', ['providerRecordId' => $providerRecordId]);

        return true;
    }

    /**
     * How many files a provider keeps, which it is not switched off under (INT-15).
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public function keptAt(InstalledProvider $provider): int
    {
        return $provider->recordId === null ? 0 : StoredFile::query()->where('provider_id', $provider->recordId)->count();
    }

    /**
     * The files whose own keys are kept under keys other than the current ones (SEC-64), oldest first.
     *
     * @return list<StoredFile>
     *
     * @throws \RuntimeException When a stored key is not in the encrypted form.
     */
    public function keysUnderOldKeys(): array
    {
        $found = [];
        foreach (StoredFile::query()->whereNotNull('encrypted_key')->orderBy('id')->lazyById() as $file) {
            if ($this->keyring->needsReencryption(self::keyPurpose(), (string) $file->encrypted_key)) {
                $found[] = $file;
            }
        }

        return $found;
    }

    /**
     * Encrypt one file's own key again under the current keys, read under its row's lock. The caller is
     * inside a transaction, with its actor set; the file itself does not change.
     *
     * @param  string  $fileId  The file's id.
     * @return bool Whether it was under old keys and is now under the current ones.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    public function reencryptKey(string $fileId): bool
    {
        $file = StoredFile::query()->where('public_id', $fileId)->lockForUpdate()->first();
        if ($file === null || $file->encrypted_key === null || ! $this->keyring->needsReencryption(self::keyPurpose(), $file->encrypted_key)) {
            return false;
        }
        $file->encrypted_key = $this->keyring->encrypt(self::keyPurpose(), $this->keyring->decrypt(self::keyPurpose(), $file->encrypted_key));
        $file->save();

        return true;
    }

    /**
     * A merge moves no file anywhere, so nothing refuses it.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Give the person kept the files of the person merged, for every purpose whose files belong to a
     * person. Which of them a part then keeps is that part's to decide.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $purposes = array_map(static fn (FilePurpose $purpose): string => $purpose->key, $this->purposes->ownedBy(Person::class));
        if ($purposes === []) {
            return;
        }
        foreach (StoredFile::query()->whereIn('purpose', $purposes)->where('owner_id', $merge->from->id)->orderBy('id')->get() as $file) {
            $file->owner_id = $merge->to->id;
            $file->save();
        }
    }

    /**
     * The row of a record a file of a purpose belongs to.
     *
     * @param  FilePurpose  $purpose  The purpose.
     * @param  Model&AuditedRecord  $owner  The record.
     *
     * @throws \LogicException When the record is not of the purpose's kind, or is not saved.
     */
    private function ownerId(FilePurpose $purpose, Model&AuditedRecord $owner): int
    {
        $key = $owner->getKey();
        if (! $owner instanceof $purpose->owner || ! $owner->exists || ! is_int($key)) {
            throw new \LogicException("A file of the purpose {$purpose->key} belongs to a saved ".substr((string) strrchr('\\'.$purpose->owner, '\\'), 1).'.');
        }

        return $key;
    }

    /**
     * The query of a record's files for a purpose.
     *
     * @param  string  $purpose  The purpose.
     * @param  int  $ownerId  The record's row.
     * @return Builder<StoredFile>
     */
    private function holding(string $purpose, int $ownerId): Builder
    {
        return StoredFile::query()->where('purpose', $purpose)->where('owner_id', $ownerId);
    }

    /**
     * The storage provider new files go to, and the provider itself, guarded.
     *
     * @return array{0: InstalledProvider, 1: StorageProvider}|Refusal A refusal with code `unavailable`
     *                                                                 when none is in use, several are and
     *                                                                 the setting names none, or the one it
     *                                                                 names is not in use.
     */
    private function chosenProvider(): array|Refusal
    {
        $named = trim($this->settings->text(FilesSettings::PROVIDER));
        $handed = $this->registry->ofCapability(Capability::StorageProvider);
        $chosen = null;
        if ($named === '') {
            if (count($handed) !== 1) {
                return $this->unavailable($handed === [] ? 'No storage provider is in use, so no file can be kept.' : 'More than one storage provider is in use, and the setting '.FilesSettings::PROVIDER.' names none of them.');
            }
            $chosen = $handed[0];
        } else {
            foreach ($handed as $provider) {
                if ($provider->id->value === $named) {
                    $chosen = $provider;
                }
            }
            if ($chosen === null) {
                return $this->unavailable('The storage provider the setting '.FilesSettings::PROVIDER.' names is not in use, so no file can be kept.');
            }
        }
        $storage = $this->registry->storageProvider($chosen);

        return $storage instanceof Refusal ? $storage : [$chosen, $storage];
    }

    /**
     * The storage provider that keeps a file, by its record, guarded, for some work.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  ProviderWork  $work  What it is wanted for.
     * @return StorageProvider|Refusal A refusal with code `unavailable` when it is no longer installed, is
     *                                 off, or cannot be made.
     */
    private function keeping(int $providerRecordId, ProviderWork $work): StorageProvider|Refusal
    {
        foreach ($this->registry->installed() as $provider) {
            if ($provider->recordId === $providerRecordId) {
                $storage = $this->registry->storageProvider($provider, $work);

                return $storage instanceof Refusal && $storage->code !== RefusalCode::Unavailable ? $this->unavailable('The storage provider that keeps the file cannot be used now.') : $storage;
            }
        }

        return $this->unavailable('The storage provider that keeps the file is no longer installed.');
    }

    /**
     * The database connection, as Laravel's own, which runs a step after a rollback.
     *
     * @throws \LogicException When it is not one of Laravel's connections.
     */
    private function connection(): Connection
    {
        if (! $this->database instanceof Connection) {
            throw new \LogicException('Stored files need one of Laravel\'s connections.');
        }

        return $this->database;
    }

    /**
     * The refusal of a file that cannot be kept or opened now.
     *
     * @param  string  $message  Why, in words for an admin.
     */
    private function unavailable(string $message): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $message, 'Files cannot be kept or opened now; the storage provider\'s own test, or its faults, say why.');
    }
}
