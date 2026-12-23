<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Integrations\Capability;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Models\Files\StoredFile;
use App\Services\Audit\AuditRecordNames;
use App\Services\Files\StoragePluginSetting;
use App\Services\Files\StoredFileKeys;
use App\Services\Files\StoredFiles;
use App\Services\Files\StoredFilesBackup;
use App\Services\Integrations\PluginDependents;
use App\Support\Audit\DeleteGuards;
use App\Support\Files\FilePurposes;
use App\Support\Files\FilesQueue;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * The files part (SEC-17, SEC-62, CNT-3): every file the system keeps, kept
 * and opened through {@see StoredFiles} alone, each for a purpose a part declares in {@see FilePurposes}
 * and belonging to one record of that purpose's type. The part declares no purpose and no operation of
 * its own: each part that keeps files declares its purposes, and the operations that take or give them.
 *
 * The part declares no purpose and no operation of its own: each part that keeps files declares its
 * purposes, and the operations that take or give them. The storage plugin new files go to is a setting,
 * and that plugin is not switched off while the setting names it; a plugin that keeps a file is not
 * switched off. The files' own keys are a re-encryptable store, and a merge moves a person's files to
 * the person kept. A record of a type some purpose names is not deleted while it holds a file: the
 * audited delete asks the part ({@see DeleteGuards}) and throws, and the part that owns the record
 * removes its files first ({@see StoredFiles::removeAllOf()}).
 */
final class FilesServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        // A record that holds a file is never deleted: its part removes the files first.
        $this->app->singleton(FilePurposes::class, fn (Application $app): FilePurposes => new FilePurposes(function (string $owner) use ($app): void {
            $app->make(DeleteGuards::class)->add($owner, function (Model $record) use ($app): void {
                $app->make(StoredFiles::class)->refuseOwnerDelete($record);
            });
        }));
        $this->app->singleton(FilesQueue::class, static fn (): FilesQueue => new FilesQueue);
        $this->app->singleton(StoredFiles::class);
        $this->app->singleton(StoredFileKeys::class);
        $this->app->singleton(StoragePluginSetting::class);
        $this->app->singleton(StoredFilesBackup::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $this->nameInTheTrail();
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (FilesSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        $dependents = $this->app->make(PluginDependents::class);
        // New files go to the plugin the setting names, or the one that is on (INT-15).
        $dependents->namedBySetting(
            FilesSettings::PLUGIN,
            static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::StorageInterface,
            'that new files are kept at',
        );
        // The setting names only a storage plugin that is on and fits, so no upload stops with nothing saying so (INT-13, INT-15).
        $checks->add(FilesSettings::PLUGIN, fn (string|int|bool|array $value): ?string => is_string($value) ? $this->app->make(StoragePluginSetting::class)->problem($value) : 'This is a storage plugin\'s id, or empty.');
        $dependents->choosingSetting(FilesSettings::PLUGIN, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(StoragePluginSetting::class)->problem($value)));
        // The files it keeps are opened there, so it is not switched off while it keeps one.
        $dependents->add(function (InstalledPlugin $plugin): ?string {
            $kept = $plugin->manifest->capability === Capability::StorageInterface ? $this->app->make(StoredFiles::class)->keptAt($plugin) : 0;

            return $kept === 0 ? null : "It keeps {$kept} stored files, which are opened there.";
        });

        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('storedFileKeys', fn (): StoredFileKeys => $this->app->make(StoredFileKeys::class));
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(StoredFiles::class));
    }

    /**
     * Name a stored file in the audit trail by the record it belongs to (AUD-7), which its purpose
     * names: a person's photo by the person, a document's file by the document. The records are read in one
     * statement for each type of owner.
     */
    private function nameInTheTrail(): void
    {
        $names = $this->app->make(AuditRecordNames::class);
        $names->addNamedBy(StoredFile::class, function (array $files) use ($names): array {
            /** @var list<StoredFile> $files */
            $purposes = $this->app->make(FilePurposes::class);
            $keys = [];
            foreach ($files as $file) {
                $owner = $purposes->find($file->purpose)?->owner;
                if ($owner !== null) {
                    $keys[$owner][] = $file->owner_id;
                }
            }
            $owners = [];
            foreach ($keys as $owner => $rowKeys) {
                $owners[$owner] = $names->namesByRowKey($owner, $rowKeys);
            }
            $named = [];
            foreach ($files as $file) {
                $owner = $purposes->find($file->purpose)?->owner;
                $name = $owner === null ? null : ($owners[$owner][$file->owner_id] ?? null);
                if ($name !== null) {
                    $named[$file->public_id] = $name;
                }
            }

            return $named;
        });
    }
}
