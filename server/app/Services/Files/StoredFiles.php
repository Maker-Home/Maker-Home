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
use App\Enums\Integrations\StorageProviderAbility;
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
 * is written. A file kept encrypted has no fingerprint of its plain bytes in its record, which the sealed
 * stream proves already, so neither the record nor the audit trail can confirm a guessed document. A file
 * is kept inside the transaction of the change it belongs to: the removal at the provider is promised
 * the moment the put is answered, before anything else can fail, so that transaction rolling back
 * removes it again, and a put that is refused is followed by a removal of the name, since a put the guard
 * discards as late or nonsense may have stored it. So no file stands without a record; only a process
 * killed between the put and the commit leaves one, under a name nothing records, which
 * {@see unrecorded()} names for an admin.
 *
 * What a provider or the registry refuses is answered as this class's own `unavailable`, whose words name
 * nothing of where or how the provider keeps files; the provider's own words go to the log with its name.
 *
 * A file is opened at the provider that keeps it, whatever the setting names now, in any state but off,
 * and is held to its size and fingerprint as it is read ({@see OpenedFile}). A download says it must not
 * be stored and is sent as an attachment ({@see StoredFileDownload}). Removing a file removes its record
 * in the change's transaction and pushes a job, in that same transaction, that removes it from the
 * provider once the change has committed. A record that files belong to is never deleted while it holds
 * one: the part that owns it removes them first ({@see removeAllOf()}), and a delete that finds one left
 * is a mistake in the code ({@see refuseOwnerDelete()}).
 */
final readonly class StoredFiles implements PersonReferenceHolder
{
    /** The keyring's purpose for the files' own keys. */
    public const string KEY_PURPOSE = 'storedFileKeys';

    /** How many locations are asked of a provider at a time. */
    private const int PAGE = 500;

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
        $recordId = (int) $provider->recordId;
        $key = $declared->encrypted ? $this->random->bytes(EncryptedFileWriter::KEY_BYTES) : null;
        // Wrapped before the put, so nothing that can fail stands between the put and its removal's promise.
        $encryptedKey = $key === null ? null : $this->keyring->encrypt(self::keyPurpose(), $key);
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
            $name = substr($hex, 0, 2).'/'.substr($hex, 2, 2).'/'.$hex;
            $entry = $storage->put(new StorageObject($name, new \SplFileObject($local, 'rb'), $taken->keptSizeBytes, $taken->keptSha256));
            if ($entry instanceof Refusal) {
                $this->removeKept($recordId, new StorageEntry($name, $taken->keptSizeBytes, $taken->keptSha256));

                return $this->refusedBy($provider->name(), 'put', $entry, 'The file cannot be kept now.');
            }
            $connection->afterRollBack(function () use ($recordId, $entry): void {
                $this->removeKept($recordId, $entry);
            });
        } finally {
            @unlink($local);
        }
        $file = new StoredFile([
            'purpose' => $purpose,
            'owner_id' => $ownerId,
            'file_type' => $taken->type,
            'size_bytes' => $taken->sizeBytes,
            'sha256' => $declared->encrypted ? null : $taken->sha256,
            'provider_id' => $recordId,
            'location' => $entry->location,
            'kept_size_bytes' => $entry->sizeBytes,
            'kept_sha256' => $entry->sha256,
            'encrypted_key' => $encryptedKey,
        ]);
        $file->save();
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
        $kept = $this->openKept($file->provider_id, new StorageEntry($file->location, $file->kept_size_bytes, $file->kept_sha256));
        if ($kept instanceof Refusal) {
            $this->log->warning('A stored file could not be opened', ['storedFileId' => $file->public_id]);

            return $kept;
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
        $this->removeRecorded($file);

        return true;
    }

    /**
     * Remove every file a record has for a purpose, inside the transaction of the change, as
     * {@see remove()} removes one. The part that owns the record calls it before the record is deleted.
     *
     * @param  string  $purpose  What they are for.
     * @param  Model&AuditedRecord  $owner  The record.
     * @return int How many were removed.
     *
     * @throws \LogicException When the purpose is not declared, the record is not of its kind, or no
     *                         transaction is open.
     */
    public function removeAllOf(string $purpose, Model&AuditedRecord $owner): int
    {
        $ownerId = $this->ownerId($this->purposes->get($purpose), $owner);
        if ($this->connection()->transactionLevel() === 0) {
            throw new \LogicException('Files are removed inside the transaction of the change they belong to.');
        }
        $removed = 0;
        foreach ($this->holding($purpose, $ownerId)->orderBy('id')->lockForUpdate()->get() as $file) {
            $this->removeRecorded($file);
            $removed++;
        }

        return $removed;
    }

    /**
     * Refuse the deletion of a record that still holds files of any purpose, which would leave them with
     * no record to reach them by and no part to remove them (decision 51). Called as any record is
     * deleted; a record of a kind no purpose names is let go.
     *
     * @param  Model  $record  The record being deleted.
     *
     * @throws \LogicException When it holds a file: its part removes them first, with {@see removeAllOf()}.
     */
    public function refuseOwnerDelete(Model $record): void
    {
        $purposes = array_map(static fn (FilePurpose $purpose): string => $purpose->key, $this->purposes->ownedBy($record::class));
        $key = $record->getKey();
        if ($purposes === [] || ! is_int($key)) {
            return;
        }
        $held = StoredFile::query()->whereIn('purpose', $purposes)->where('owner_id', $key)->count();
        if ($held > 0) {
            throw new \LogicException('A '.substr((string) strrchr('\\'.$record::class, '\\'), 1)." that holds {$held} stored files is not deleted: its part removes them first, with StoredFiles::removeAllOf().");
        }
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
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $removed = $storage[1]->remove($entry);
        if ($removed instanceof Refusal && $removed->code === RefusalCode::NotFound) {
            return true;
        }
        if ($removed instanceof Refusal) {
            return $this->refusedBy($storage[0], 'remove', $removed, 'The file cannot be removed from where it is kept now.');
        }
        $this->log->info('File removed from its storage provider', ['providerRecordId' => $providerRecordId]);

        return true;
    }

    /**
     * What a provider keeps of a file, as it keeps it, encrypted where its purpose asks: for a backup of
     * the files ({@see StoredFilesBackup}), which never decrypts one.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  StorageEntry  $entry  Where it keeps the file.
     * @return \SplFileObject|Refusal A refusal with code `unavailable` when the provider does not give it.
     */
    public function openKept(int $providerRecordId, StorageEntry $entry): \SplFileObject|Refusal
    {
        $storage = $this->keeping($providerRecordId, ProviderWork::Past);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $kept = $storage[1]->open($entry);

        return $kept instanceof Refusal ? $this->refusedBy($storage[0], 'open', $kept, 'The file cannot be opened now.') : $kept;
    }

    /**
     * Whether a provider holds a file, for a backup's restore.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  StorageEntry  $entry  Where it keeps the file.
     * @return bool|Refusal A refusal with code `unavailable` when the provider cannot say.
     */
    public function holdsKept(int $providerRecordId, StorageEntry $entry): bool|Refusal
    {
        $storage = $this->keeping($providerRecordId, ProviderWork::Past);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $holds = $storage[1]->holds($entry);

        return $holds instanceof Refusal ? $this->refusedBy($storage[0], 'holds', $holds, 'Whether the file is kept cannot be said now.') : $holds;
    }

    /**
     * Put a file back at the provider its record names, as a backup holds it, for a restore. Its record
     * is not changed: the caller checks that the provider keeps it where the record says.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  StorageObject  $object  The file as it is kept, under the location its record names.
     * @return StorageEntry|Refusal A refusal with code `unavailable` when the provider does not take it.
     */
    public function putKept(int $providerRecordId, StorageObject $object): StorageEntry|Refusal
    {
        $storage = $this->keeping($providerRecordId, ProviderWork::Ongoing);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $entry = $storage[1]->put($object);

        return $entry instanceof Refusal ? $this->refusedBy($storage[0], 'put', $entry, 'The file cannot be put back now.') : $entry;
    }

    /**
     * The objects a provider holds that no record names (docs/design.md SEC-17): what a process killed
     * between a put and its commit left, for an admin to look at. It changes nothing.
     *
     * @param  InstalledProvider  $provider  The provider, which must declare that it lists.
     * @return list<string>|Refusal Their locations, in byte order; a refusal with code `unavailable` when
     *                              it cannot be listed now, or does not list.
     */
    public function unrecorded(InstalledProvider $provider): array|Refusal
    {
        if ($provider->recordId === null || ! $provider->can(StorageProviderAbility::Lists)) {
            return $this->unavailable('That storage provider does not list what it holds, so nothing can be compared with the records.');
        }
        $storage = $this->keeping($provider->recordId, ProviderWork::Past);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $found = [];
        $after = null;
        do {
            $page = $storage[1]->held($after, self::PAGE);
            if ($page instanceof Refusal) {
                return $this->refusedBy($storage[0], 'held', $page, 'What the provider holds cannot be listed now.');
            }
            $recorded = $page === [] ? [] : StoredFile::query()->where('provider_id', $provider->recordId)->whereIn('location', $page)->pluck('location')->all();
            foreach (array_diff($page, $recorded) as $location) {
                $found[] = $location;
            }
            $after = $page === [] ? null : $page[count($page) - 1];
        } while (count($page) === self::PAGE);

        return $found;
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
     * Empty the plain fingerprint of every file kept encrypted that still has one, each through the audit
     * path: a row written before such a file kept none (SEC-4, AUD-9). For the migration that does it once.
     *
     * @return int How many rows were changed.
     */
    public function forgetPlainFingerprints(): int
    {
        $changed = 0;
        foreach (StoredFile::query()->whereNotNull('encrypted_key')->whereNotNull('sha256')->orderBy('id')->lazyById() as $file) {
            $file->sha256 = null;
            $file->save();
            $changed++;
        }

        return $changed;
    }

    /**
     * Remove a file's record, and push the job that removes it from its provider once the change commits.
     *
     * @param  StoredFile  $file  The file, read under its row's lock.
     */
    private function removeRecorded(StoredFile $file): void
    {
        $file->delete();
        $this->jobs->dispatch((new RemoveKeptFile($file->provider_id, $file->location, $file->kept_size_bytes, $file->kept_sha256))->onQueue($this->queue->name));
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

        return $storage instanceof Refusal ? $this->refusedBy($chosen->name(), 'make', $storage, 'No file can be kept now.') : [$chosen, $storage];
    }

    /**
     * The storage provider that keeps a file, by its record, guarded, for some work, with its name.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  ProviderWork  $work  What it is wanted for.
     * @return array{0: string, 1: StorageProvider}|Refusal A refusal with code `unavailable` when it is no
     *                                                      longer installed, is off, or cannot be made.
     */
    private function keeping(int $providerRecordId, ProviderWork $work): array|Refusal
    {
        foreach ($this->registry->installed() as $provider) {
            if ($provider->recordId === $providerRecordId) {
                $storage = $this->registry->storageProvider($provider, $work);

                return $storage instanceof Refusal ? $this->refusedBy($provider->name(), 'make', $storage, 'The storage provider that keeps the file cannot be used now.') : [$provider->name(), $storage];
            }
        }
        $this->log->warning('The storage provider that keeps a file is not installed', ['providerRecordId' => $providerRecordId]);

        return $this->unavailable('The storage provider that keeps the file is no longer installed.');
    }

    /**
     * This class's own refusal in place of one a provider or the registry gave, whose words, which may say
     * where the server keeps files, go to the log alone (API-3).
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $call  What it was asked.
     * @param  Refusal  $refused  What it answered.
     * @param  string  $message  What the caller is told.
     */
    private function refusedBy(string $provider, string $call, Refusal $refused, string $message): Refusal
    {
        $this->log->warning('The storage provider refused', ['provider' => $provider, 'call' => $call, 'code' => $refused->code->value, 'reason' => $refused->message]);

        return $this->unavailable($message);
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
