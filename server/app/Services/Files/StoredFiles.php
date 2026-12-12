<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Contracts\AuditedRecord;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StoredObject;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\StorageAbility;
use App\Jobs\Files\RemoveKeptFile;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Integrations\GuardedStoragePlugin;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\DeleteGuards;
use App\Support\Audit\RecordGone;
use App\Support\Files\EncryptedFileWriter;
use App\Support\Files\FileIntake;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesQueue;
use App\Support\Files\FilesSettings;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDownload;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\PersonMerge;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Settings\StoredSecret;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The one way a file is kept and opened (docs/design.md SEC-17, SEC-62, CNT-3, section 6.2; decision 51
 * of the plan). A file belongs to one record, of the type its purpose names, and every call names that
 * record: a file asked for through any other record, or for another purpose, is not found, exactly as one
 * that does not exist. Who may reach the record is the permission function's to answer, in the operation
 * that calls here; nothing here serves a file from a path or lists one without its record.
 *
 * Keeping a file reads it once: its type is decided from its bytes, never from its name, and it is held
 * to its purpose's largest size ({@see FileIntake}); a file that fails is answered as {@see FileRefused}
 * and nothing of it is kept. A file whose purpose asks is encrypted as it is read, under a key of its own,
 * which is kept under the keyring's purpose for files on the file's record. It then goes to the storage
 * plugin the setting `filesStoragePlugin` names, or the one in use when it names none, under a random
 * name, and its record is written. A file kept encrypted has no fingerprint of its plain bytes in its
 * record, which the sealed stream proves already, so neither the record nor the audit trail can
 * confirm a guessed document. A file is kept inside the transaction of the change it belongs to: the
 * removal at the plugin is promised
 * the moment the put is answered, before anything else can fail, so that transaction rolling back
 * removes it again, and a put that is refused is followed by a removal of the name, since a put the guard
 * discards as late or nonsense may have stored it. So no file stands without a record; only a process
 * killed between the put and the commit leaves one, under a name nothing records, which
 * {@see unrecorded()} names for an admin.
 *
 * Which storage plugin keeps a new file, and whether the one that keeps a file can be used, is asked of
 * the registry and the settings at each call and kept nowhere here, so a worker made before an admin put
 * a plugin in use, or named another in the setting, goes by what is on record at its next file: the
 * registry reads the plugins' records each time ({@see PluginRegistry::installed()}), and the settings
 * are read as each request and each job begins.
 *
 * What a plugin or the registry refuses is answered as this class's own `unavailable`, whose words name
 * nothing of where or how the plugin keeps files; the plugin's own words go to the log with its name.
 *
 * The file's record is read again under its row's lock before anything is put, and held until the
 * change ends, so a file is never kept for a record deleted or merged meanwhile. What the file is taken
 * into on its way to the plugin is a temporary file with no name, gone with the process however it ends.
 *
 * A file is opened at the plugin that keeps it, whatever the setting names now, in any state but off,
 * and is held to its size and fingerprint as it is read ({@see OpenedFile}). A download says it must not
 * be stored and is sent as an attachment ({@see StoredFileDownload}). Removing a file removes its record
 * in the change's transaction and pushes a job, in that same transaction, that removes it from the
 * plugin once the change has committed. A record that files belong to is never deleted while it holds
 * one: the part that owns it removes them first ({@see removeAllOf()}), and a delete that finds one left
 * is a mistake in the code ({@see refuseOwnerDelete()}).
 *
 * A record kept as written ({@see KeptAsWritten}: an agreement's version, a signature) keeps its files: they are
 * evidence of what was signed, so no file of a purpose whose record is one is ever removed, by any path, and
 * {@see remove()} and {@see removeAllOf()} refuse it before they read anything (SEC-5, AGR-2). Since such a record
 * is never deleted either, its files stand for good.
 */
final readonly class StoredFiles implements PersonReferenceHolder
{
    /** The keyring's purpose for the files' own keys. */
    public const string KEY_PURPOSE = 'storedFileKeys';

    /** How many locations are asked of a plugin at a time. */
    private const int PAGE = 500;

    /**
     * @param  PluginRegistry  $registry  The storage plugins.
     * @param  SettingsReader  $settings  Which plugin new files go to.
     * @param  ConnectionResolverInterface  $connections  The change's transaction. Its default connection is asked at each call.
     * @param  Keyring  $keyring  Keeps each file's own key.
     * @param  RandomSource  $random  Each file's key and name.
     * @param  FilePurposes  $purposes  What files are kept for.
     * @param  Dispatcher  $jobs  Pushes the removal at the plugin.
     * @param  FilesQueue  $queue  The queue it goes on.
     * @param  LoggerInterface  $log  The log.
     * @param  PluginRecords  $pluginRecords  Holds the storage plugin on while a new file's record is written.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
        private RandomSource $random,
        private FilePurposes $purposes,
        private Dispatcher $jobs,
        private FilesQueue $queue,
        private LoggerInterface $log,
        private PluginRecords $pluginRecords,
    ) {}

    /**
     * The keyring's purpose for the files' own keys.
     */
    public static function keyPurpose(): KeyPurpose
    {
        return new KeyPurpose(self::KEY_PURPOSE, 1);
    }

    /**
     * The largest file a purpose takes, in bytes: what an operation reads of a body, and no more.
     *
     * @param  string  $purpose  What it is for, as its part declared it.
     *
     * @throws \LogicException When the purpose is not declared.
     */
    public function largestBytes(string $purpose): int
    {
        return $this->purposes->get($purpose)->maxBytes;
    }

    /**
     * Keep a file for a record, inside the transaction of the change it belongs to.
     *
     * @param  string  $purpose  What it is for, as its part declared it.
     * @param  Model&AuditedRecord  $owner  The record it belongs to, saved, of the type the purpose names.
     * @param  \SplFileObject  $content  The file, read once from its start.
     * @return StoredFile|FileRefused|Refusal Refused for its type, its size or as empty, which the
     *                                        operation answers as `fileRefused`; a refusal with code
     *                                        `unavailable` when no storage plugin can take it now.
     *
     * @throws \LogicException When the purpose is not declared, the record is not of its type or not
     *                         saved, or no transaction is open.
     * @throws RecordGone When the record is no longer stored, or is a person merged into another, read
     *                    again under its row's lock.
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
        $this->holdOwner($owner, $ownerId);
        $chosen = $this->chosenPlugin();
        if ($chosen instanceof Refusal) {
            return $chosen;
        }
        [$plugin, $storage] = $chosen;
        $recordId = (int) $plugin->recordId;
        $key = $declared->encrypted ? $this->random->bytes(EncryptedFileWriter::KEY_BYTES) : null;
        // Wrapped before the put, so nothing that can fail stands between the put and its removal's promise.
        $encryptedKey = $key === null ? null : $this->keyring->encrypt(self::keyPurpose(), $key);
        $local = $this->unnamedFile();
        $taken = FileIntake::take($content, $declared, $key, $local);
        if ($taken instanceof FileRefused) {
            $this->log->info('File refused', ['purpose' => $purpose, 'reason' => $taken->reason->value]);

            return $taken;
        }
        $hex = bin2hex($this->random->bytes(16));
        $name = substr($hex, 0, 2).'/'.substr($hex, 2, 2).'/'.$hex;
        $local->rewind();
        $entry = $storage->put(new StorageObject($name, $local, $taken->keptSizeBytes, $taken->keptSha256));
        if ($entry instanceof Refusal) {
            $this->removeKept($recordId, new StoredObject($name, $taken->keptSizeBytes, $taken->keptSha256));

            return $this->refusedBy($plugin->name(), 'put', $entry, 'The file cannot be kept now.');
        }
        $connection->afterRollBack(function () use ($recordId, $entry): void {
            $this->removeKept($recordId, $entry);
        });
        // The plugin's row only now that the put is answered, so no call to it is made while the row is held;
        // a plugin switched off meanwhile is refused here and no record of the file is written. What was put
        // stays at that plugin, since a plugin that is off is not called, and a warning says so (INT-15).
        if (! $this->pluginRecords->isOnForTransaction($recordId)) {
            return $this->unavailable('The storage plugin that new files go to is not in use, so no file can be kept.');
        }
        $file = new StoredFile([
            'purpose' => $purpose,
            'owner_id' => $ownerId,
            'file_type' => $taken->type,
            'size_bytes' => $taken->sizeBytes,
            'sha256' => $declared->encrypted ? null : $taken->sha256,
            'plugin_id' => $recordId,
            'location' => $entry->path,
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
     * @throws \LogicException When the purpose is not declared or the record is not of its type.
     */
    public function of(string $purpose, Model&AuditedRecord $owner): array
    {
        $ownerId = $this->ownerId($this->purposes->get($purpose), $owner);

        return array_values($this->holding($purpose, $ownerId)->orderBy('id')->get()->all());
    }

    /**
     * Which of some records of a purpose's type hold at least one file of the purpose, in one read.
     *
     * @param  string  $purpose  What the files are for.
     * @param  list<int>  $ownerIds  The records' row keys.
     * @return array<int, true> By the row keys of those that hold one.
     *
     * @throws \LogicException When the purpose is not declared.
     */
    public function holders(string $purpose, array $ownerIds): array
    {
        $this->purposes->get($purpose);
        if ($ownerIds === []) {
            return [];
        }
        $found = [];
        foreach (StoredFile::query()->where('purpose', $purpose)->whereIn('owner_id', $ownerIds)->distinct()->pluck('owner_id') as $ownerId) {
            $found[(int) $ownerId] = true;
        }

        return $found;
    }

    /**
     * The files of a purpose that each of some records holds, in one read, each record's oldest first.
     *
     * @param  string  $purpose  What the files are for.
     * @param  list<int>  $ownerIds  The records' row keys.
     * @return array<int, list<StoredFile>> By the row keys of those that hold one; a record that holds none is left out.
     *
     * @throws \LogicException When the purpose is not declared.
     */
    public function ofOwners(string $purpose, array $ownerIds): array
    {
        $this->purposes->get($purpose);
        if ($ownerIds === []) {
            return [];
        }
        $found = [];
        foreach (StoredFile::query()->where('purpose', $purpose)->whereIn('owner_id', $ownerIds)->orderBy('id')->get() as $file) {
            $found[$file->owner_id][] = $file;
        }

        return $found;
    }

    /**
     * Open one of a record's files.
     *
     * @param  string  $purpose  What it is for.
     * @param  Model&AuditedRecord  $owner  The record it belongs to.
     * @param  string  $fileId  The file's id.
     * @return OpenedFile|Refusal A refusal with code `notFound` for a file that is not this record's for
     *                            this purpose, or is gone; `unavailable` when the plugin that keeps it
     *                            cannot give it now.
     *
     * @throws \LogicException When the purpose is not declared or the record is not of its type.
     */
    public function open(string $purpose, Model&AuditedRecord $owner, string $fileId): OpenedFile|Refusal
    {
        $file = $this->holding($purpose, $this->ownerId($this->purposes->get($purpose), $owner))->where('public_id', $fileId)->first();
        if ($file === null) {
            return StandardRefusals::notFound();
        }
        $kept = $this->openKept($file->plugin_id, new StoredObject($file->location, $file->kept_size_bytes, $file->kept_sha256));
        if ($kept instanceof Refusal) {
            $this->log->warning('A stored file could not be opened', ['storedFileId' => $file->public_id]);

            return $kept;
        }
        $key = $file->encrypted_key === null ? null : $this->keyring->decrypt(self::keyPurpose(), $file->encrypted_key);

        return new OpenedFile($file->public_id, $file->file_type, $file->size_bytes, $file->sha256, $kept, $key);
    }

    /**
     * One of a record's files as an answer: an attachment that must not be stored, naming the person
     * its record belongs to, if any, and the class its purpose declares, for the API layer to decide
     * whether the caller is given it.
     *
     * @param  string  $purpose  What it is for.
     * @param  Model&AuditedRecord  $owner  The record it belongs to.
     * @param  string  $fileId  The file's id.
     * @param  string  $name  The name it is saved under, without its extension.
     * @return StoredFileDownload|Refusal As {@see open()}.
     *
     * @throws \LogicException When the purpose is not declared or the record is not of its type.
     */
    public function download(string $purpose, Model&AuditedRecord $owner, string $fileId, string $name): StoredFileDownload|Refusal
    {
        $opened = $this->open($purpose, $owner, $fileId);
        if ($opened instanceof Refusal) {
            return $opened;
        }
        $personId = match (true) {
            $owner instanceof Person => $owner->public_id,
            $owner instanceof RecordOfPerson => Person::query()->whereKey($owner->personKey())->value('public_id'),
            default => null,
        };
        $person = is_string($personId) ? PublicId::fromText($personId) : null;

        return new StoredFileDownload($opened, $name, $person instanceof PublicId ? $person : null, $this->purposes->get($purpose)->visibility);
    }

    /**
     * Remove one of a record's files, inside the transaction of the change: its record now, and the file
     * at its plugin by a job once the change has committed.
     *
     * @param  string  $purpose  What it is for.
     * @param  Model&AuditedRecord  $owner  The record it belongs to.
     * @param  string  $fileId  The file's id.
     * @return true|Refusal A refusal with code `notFound` for a file that is not this record's for this
     *                      purpose.
     *
     * @throws \LogicException When the purpose is not declared, the record is not of its type, or its record is
     *                         kept as written, whose files are never removed but with the record by its own rule.
     */
    public function remove(string $purpose, Model&AuditedRecord $owner, string $fileId): true|Refusal
    {
        $this->refuseKeptAsWritten($purpose, $owner);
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
     * @throws \LogicException When the purpose is not declared, the record is not of its type, its record is
     *                         kept as written, whose files are never removed but with the record by its own rule, or no transaction is open.
     */
    public function removeAllOf(string $purpose, Model&AuditedRecord $owner): int
    {
        $this->refuseKeptAsWritten($purpose, $owner);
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
     * no record to reach them by and no part to remove them (decision 51). Called by the audited delete
     * of any record, a quiet one too ({@see DeleteGuards}); a record of a type no purpose names is let go.
     * The record's row is locked before the files are counted, so a file being kept for it, which holds
     * the same row ({@see keep()}), is counted once it has committed, or finds the record gone.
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
        $record->newQueryWithoutScopes()->whereKey($key)->lockForUpdate()->value($record->getKeyName());
        $held = StoredFile::query()->whereIn('purpose', $purposes)->where('owner_id', $key)->count();
        if ($held > 0) {
            throw new \LogicException('A '.substr((string) strrchr('\\'.$record::class, '\\'), 1)." that holds {$held} stored files is not deleted: its part removes them first, with StoredFiles::removeAllOf().");
        }
    }

    /**
     * Remove a file from the plugin that keeps it, where no record names it any more: after the record
     * was removed, or after the change that kept it rolled back. One already gone is removed.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  StoredObject  $entry  Where it keeps the file.
     * @return true|Refusal A refusal with code `unavailable` when the plugin cannot remove it now.
     */
    public function removeKept(int $pluginRecordId, StoredObject $entry): true|Refusal
    {
        $storage = $this->keeping($pluginRecordId);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $removed = $storage[1]->delete($entry);
        if ($removed instanceof Refusal && $removed->code === RefusalCode::NotFound) {
            return true;
        }
        if ($removed instanceof Refusal) {
            return $this->refusedBy($storage[0], 'remove', $removed, 'The file cannot be removed from where it is kept now.');
        }
        $this->log->info('File removed from its storage plugin', ['pluginRecordId' => $pluginRecordId]);

        return true;
    }

    /**
     * What a plugin keeps of a file, as it keeps it, encrypted where its purpose asks: for a backup of
     * the files ({@see StoredFilesBackup}), which never decrypts one.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  StoredObject  $entry  Where it keeps the file.
     * @return \SplFileObject|Refusal A refusal with code `unavailable` when the plugin does not give it.
     */
    public function openKept(int $pluginRecordId, StoredObject $entry): \SplFileObject|Refusal
    {
        $storage = $this->keeping($pluginRecordId);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $kept = $storage[1]->readStream($entry);

        return $kept instanceof Refusal ? $this->refusedBy($storage[0], 'open', $kept, 'The file cannot be opened now.') : $kept;
    }

    /**
     * Whether a plugin holds a file, for a backup's restore.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  StoredObject  $entry  Where it keeps the file.
     * @return bool|Refusal A refusal with code `unavailable` when the plugin cannot say.
     */
    public function holdsKept(int $pluginRecordId, StoredObject $entry): bool|Refusal
    {
        $storage = $this->keeping($pluginRecordId);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $holds = $storage[1]->exists($entry);

        return $holds instanceof Refusal ? $this->refusedBy($storage[0], 'holds', $holds, 'Whether the file is kept cannot be said now.') : $holds;
    }

    /**
     * Put a file back at the plugin its record names, as a backup holds it, for a restore. Its record
     * is not changed: the caller checks that the plugin keeps it where the record says. A plugin
     * that is off is not asked (INT-15).
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  StorageObject  $object  The file as it is kept, under the location its record names.
     * @return StoredObject|Refusal A refusal with code `unavailable` when the plugin does not take it.
     */
    public function putKept(int $pluginRecordId, StorageObject $object): StoredObject|Refusal
    {
        $storage = $this->keeping($pluginRecordId);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $entry = $storage[1]->putBack($object);

        return $entry instanceof Refusal ? $this->refusedBy($storage[0], 'put', $entry, 'The file cannot be put back now.') : $entry;
    }

    /**
     * The objects a plugin holds that no record names (docs/design.md SEC-17): what a process killed
     * between a put and its commit left, for an admin to look at. It changes nothing.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which must declare that it lists.
     * @return list<string>|Refusal Their locations, in byte order; a refusal with code `unavailable` when
     *                              it cannot be listed now, or does not list.
     */
    public function unrecorded(InstalledPlugin $plugin): array|Refusal
    {
        if ($plugin->recordId === null || ! $plugin->can(StorageAbility::Lists)) {
            return $this->unavailable('That storage plugin does not list what it holds, so nothing can be compared with the records.');
        }
        $storage = $this->keeping($plugin->recordId);
        if ($storage instanceof Refusal) {
            return $storage;
        }
        $found = [];
        $after = null;
        do {
            $page = $storage[1]->list($after, self::PAGE);
            if ($page instanceof Refusal) {
                return $this->refusedBy($storage[0], 'held', $page, 'What the plugin holds cannot be listed now.');
            }
            $recorded = $page === [] ? [] : StoredFile::query()->where('plugin_id', $plugin->recordId)->whereIn('location', $page)->pluck('location')->all();
            foreach (array_diff($page, $recorded) as $location) {
                $found[] = $location;
            }
            $after = $page === [] ? null : $page[count($page) - 1];
        } while (count($page) === self::PAGE);

        return $found;
    }

    /**
     * How many files a plugin keeps, which it is not switched off under (INT-15).
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function keptAt(InstalledPlugin $plugin): int
    {
        return $plugin->recordId === null ? 0 : StoredFile::query()->where('plugin_id', $plugin->recordId)->count();
    }

    /**
     * The files whose own keys are kept under keys other than the current ones (SEC-64), oldest first,
     * read a chunk of rows at a time with their id and key alone, so no number of files is held at once.
     *
     * @return \Generator<int, StoredSecret> Each by the file's public id.
     */
    public function keysUnderOldKeys(): \Generator
    {
        foreach (StoredFile::query()->whereNotNull('encrypted_key')->select(['id', 'public_id', 'purpose', 'encrypted_key'])->lazyById() as $file) {
            $key = (string) $file->encrypted_key;
            if ($this->keyring->needsReencryption(self::keyPurpose(), $key)) {
                yield new StoredSecret($file->public_id, StoredSecret::keysOf($key));
            }
        }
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
        $keyPurpose = self::keyPurpose();
        if ($file === null || $file->encrypted_key === null || ! $this->keyring->needsReencryption($keyPurpose, $file->encrypted_key)) {
            return false;
        }
        $file->encrypted_key = $this->keyring->encrypt($keyPurpose, $this->keyring->decrypt($keyPurpose, $file->encrypted_key));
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
     * Refuse removing a file of a purpose whose record is kept as written ({@see KeptAsWritten}): such a record
     * keeps its files, which are evidence of what it holds, but while the record itself is being removed by its
     * part's own rule ({@see KeptAsWritten::removeUnderRule()}), as a version of a document nobody signed is
     * (AGR-1). It names no purpose: it is asked of the purpose's declared owner, before anything is read.
     *
     * @param  string  $purpose  What the file is for.
     * @param  Model  $owner  The record the file is removed from.
     *
     * @throws \LogicException When the purpose is not declared, or its record is kept as written and not being removed.
     */
    private function refuseKeptAsWritten(string $purpose, Model $owner): void
    {
        $removing = method_exists($owner, 'isBeingRemovedUnderRule') && $owner->isBeingRemovedUnderRule() === true;
        if (! $removing && in_array(KeptAsWritten::class, class_uses_recursive($this->purposes->get($purpose)->owner), true)) {
            throw new \LogicException('A file of a record kept as written is never removed.');
        }
    }

    /**
     * Remove a file's record, and push the job that removes it from its plugin once the change commits.
     *
     * @param  StoredFile  $file  The file, read under its row's lock.
     */
    private function removeRecorded(StoredFile $file): void
    {
        $file->delete();
        $this->jobs->dispatch((new RemoveKeptFile($file->plugin_id, $file->location, $file->kept_size_bytes, $file->kept_sha256))->onQueue($this->queue->name));
    }

    /**
     * Read a file's record again under its row's lock, held until the change ends, so a delete or a
     * merge of it waits for the file's change, and the file is not kept for a record that is gone or
     * merged ({@see refuseOwnerDelete()}, {@see moveReferences()}).
     *
     * @param  Model&AuditedRecord  $owner  The record.
     * @param  int  $ownerId  Its row.
     *
     * @throws RecordGone When it is no longer stored, or is a person merged into another.
     */
    private function holdOwner(Model&AuditedRecord $owner, int $ownerId): void
    {
        $held = $owner->newQueryWithoutScopes()->whereKey($ownerId)->sharedLock()->first();
        if ($held === null || ($held instanceof Person && $held->merged_into_person_id !== null)) {
            throw new RecordGone('The record a file was being kept for was deleted or merged meanwhile.');
        }
    }

    /**
     * A file in the temporary folder with no name: made, opened and then unlinked, so it is gone with
     * the process however it ends, a process killed at its time limit too (SEC-17).
     *
     * @throws \RuntimeException When it cannot be made.
     */
    private function unnamedFile(): \SplFileObject
    {
        $path = tempnam(sys_get_temp_dir(), 'mhStoredFile');
        if ($path === false) {
            throw new \RuntimeException('A temporary file could not be made for the file.');
        }
        try {
            $file = new \SplFileObject($path, 'w+b');
        } finally {
            @unlink($path);
        }

        return $file;
    }

    /**
     * The row of a record a file of a purpose belongs to.
     *
     * @param  FilePurpose  $purpose  The purpose.
     * @param  Model&AuditedRecord  $owner  The record.
     *
     * @throws \LogicException When the record is not of the purpose's type, or is not saved.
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
     * The storage plugin new files go to, and the plugin itself, guarded.
     *
     * @return array{0: InstalledPlugin, 1: GuardedStoragePlugin}|Refusal A refusal with code `unavailable`
     *                                                                    when none is in use, several are and
     *                                                                    the setting names none, or the one it
     *                                                                    names is not in use.
     */
    private function chosenPlugin(): array|Refusal
    {
        $named = trim($this->settings->text(FilesSettings::PLUGIN));
        $handed = $this->registry->ofCapability(Capability::StorageInterface);
        $chosen = null;
        if ($named === '') {
            if (count($handed) !== 1) {
                return $this->unavailable($handed === [] ? 'No storage plugin is in use, so no file can be kept.' : 'More than one storage plugin is in use, and the setting '.FilesSettings::PLUGIN.' names none of them.');
            }
            $chosen = $handed[0];
        } else {
            foreach ($handed as $plugin) {
                if ($plugin->id->value === $named) {
                    $chosen = $plugin;
                }
            }
            if ($chosen === null) {
                return $this->unavailable('The storage plugin the setting '.FilesSettings::PLUGIN.' names is not in use, so no file can be kept.');
            }
        }
        $storage = $this->registry->storagePlugin($chosen);

        return $storage instanceof Refusal ? $this->refusedBy($chosen->name(), 'make', $storage, 'No file can be kept now.') : [$chosen, $storage];
    }

    /**
     * The storage plugin that keeps a file, by its record, guarded, with its name: one that is on, since
     * a file is opened where it is kept (INT-15).
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @return array{0: string, 1: GuardedStoragePlugin}|Refusal A refusal with code `unavailable` when it
     *                                                           is no longer installed, is off, or cannot
     *                                                           be made.
     */
    private function keeping(int $pluginRecordId): array|Refusal
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $pluginRecordId) {
                $storage = $this->registry->storagePlugin($plugin);

                return $storage instanceof Refusal ? $this->refusedBy($plugin->name(), 'make', $storage, 'The storage plugin that keeps the file cannot be used now.') : [$plugin->name(), $storage];
            }
        }
        $this->log->warning('The storage plugin that keeps a file is not installed', ['pluginRecordId' => $pluginRecordId]);

        return $this->unavailable('The storage plugin that keeps the file is no longer installed.');
    }

    /**
     * This class's own refusal in place of one a plugin or the registry gave, whose words, which may say
     * where the server keeps files, go to the log alone (API-3).
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $call  What it was asked.
     * @param  Refusal  $refused  What it answered.
     * @param  string  $message  What the caller is told.
     */
    private function refusedBy(string $plugin, string $call, Refusal $refused, string $message): Refusal
    {
        $this->log->warning('The storage plugin refused', ['plugin' => $plugin, 'call' => $call, 'code' => $refused->code->value, 'reason' => $refused->message]);

        return $this->unavailable($message);
    }

    /**
     * The database connection, as Laravel's own, which runs a step after a rollback.
     *
     * @throws \LogicException When it is not one of Laravel's connections.
     */
    private function connection(): Connection
    {
        if (! $this->connections->connection() instanceof Connection) {
            throw new \LogicException('Stored files need one of Laravel\'s connections.');
        }

        return $this->connections->connection();
    }

    /**
     * The refusal of a file that cannot be kept or opened now.
     *
     * @param  string  $message  Why, in words for an admin.
     */
    private function unavailable(string $message): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $message, 'Files cannot be kept or opened now; the storage plugin\'s own test, or its faults, say why.');
    }
}
