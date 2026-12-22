<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Programs\ProgramInclude;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\DirectorySyncs\ReadDirectorySync;
use App\Http\Resources\DirectorySyncs\DirectorySync as DirectorySyncResource;
use App\Jobs\DirectorySyncs\RunDirectorySyncs;
use App\Models\DirectorySyncs\DirectorySync;
use App\Services\Audit\AuditRecordNames;
use App\Services\DirectorySyncs\ChatChannelListing;
use App\Services\DirectorySyncs\DirectorySyncMarks;
use App\Services\DirectorySyncs\DirectorySyncMemberMarks;
use App\Services\DirectorySyncs\DirectorySyncPathResolver;
use App\Services\DirectorySyncs\DirectorySyncResources;
use App\Services\DirectorySyncs\DirectorySyncRuns;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Services\DirectorySyncs\DirectorySyncsReferenceHolder;
use App\Services\DirectorySyncs\ProgramDirectorySyncsInclude;
use App\Services\Includes\RecordIncludes;
use App\Services\Integrations\PluginDependents;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\DirectorySyncs\DirectorySyncNotices;
use App\Support\DirectorySyncs\DirectorySyncSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The channels part (docs/design.md SLK-4, D96, D288, INT-15): directory syncs, each a channel at a
 * chat plugin that follows a set of people, and the run that keeps each to its set.
 *
 * It resolves the path parameter `directorySyncId`, and answers a directory sync as its read gives
 * it for the check of a write's `If-Match`; declares the bound on removals in one run and its
 * check; registers the run as a job a person may schedule and schedules it every ten minutes; declares
 * its three notices; moves a merged person's working rows; and says that a chat plugin with directory
 * syncs still serves them, so it is not switched off while it has any. Its operations are in
 * `routes/api/channels.php`.
 */
final class DirectorySyncsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ProgramDirectorySyncsInclude::class);
        $this->app->singleton(ChatChannelListing::class);
        $this->app->singleton(DirectorySyncResources::class);
        $this->app->singleton(DirectorySyncMarks::class);
        $this->app->singleton(DirectorySyncMemberMarks::class);
        $this->app->singleton(DirectorySyncPathResolver::class);
        $this->app->singleton(DirectorySyncRuns::class);
        $this->app->singleton(DirectorySyncs::class);
        $this->app->singleton(DirectorySyncsReferenceHolder::class);
    }

    /**
     * Declare the path parameter, the setting, the job, the notices, the merge and what a plugin serves.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A sync is named by its channel's name.
        $recordNames->addNamedBy(DirectorySync::class, AuditRecordNames::each(static fn (DirectorySync $sync): string => $sync->channel_name));
        $paths = $this->app->make(PathRecords::class);
        $paths->register('directorySyncId', fn (): PathRecordResolver => $this->app->make(DirectorySyncPathResolver::class));
        $paths->registerResource('directorySyncId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'directorySyncId', DirectorySync::class, ReadDirectorySync::class, fn (DirectorySync $channel): DirectorySyncResource => $this->app->make(DirectorySyncResources::class)->one($channel)));

        $this->app->make(SettingDeclarations::class)->declare(DirectorySyncSettings::declaration(), SettingGroup::Communications);
        $this->app->make(SettingChecks::class)->add(DirectorySyncSettings::REMOVALS_PER_RUN, SettingChecks::between(1, DirectorySyncSettings::MOST_REMOVALS_PER_RUN));

        $this->app->make(SchedulableJobs::class)->register(RunDirectorySyncs::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(RunDirectorySyncs::class)->name(RunDirectorySyncs::key())->everyTenMinutes();
        });

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (DirectorySyncNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DirectorySyncsReferenceHolder::class));

        // A directory sync at a chat plugin sends it work (INT-15), so it is switched off only once none is left.
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            $count = $plugin->recordId === null ? 0 : $this->app->make(DirectorySyncs::class)->countAt($plugin->recordId);

            return $count === 0 ? null : "It has {$count} directory syncs; stop syncing them first.";
        });
        $this->app->make(RecordIncludes::class)->add(ProgramInclude::DirectorySyncs, fn (): RecordInclude => $this->app->make(ProgramDirectorySyncsInclude::class));
    }
}
