<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SettingGroup;
use App\Jobs\Tasks\PostNewTasks;
use App\Jobs\Tasks\PostTaskListSummaries;
use App\Listeners\Tasks\MakeStartingTaskLists;
use App\Listeners\Tasks\MarkFailedJobTries;
use App\Models\Tasks\TaskAssignment;
use App\Models\Tasks\TaskList;
use App\Models\Tasks\TaskListDestination;
use App\Models\Tasks\TaskListRole;
use App\Models\Tasks\TaskNote;
use App\Models\Tasks\TaskResolution;
use App\Services\Audit\AuditRecordNames;
use App\Services\Integrations\PluginDependents;
use App\Services\Tasks\CountedTasks;
use App\Services\Tasks\Details\GoneQuiet;
use App\Services\Tasks\Details\GuardianMissing;
use App\Services\Tasks\Details\MembersWithoutAccessYet;
use App\Services\Tasks\Details\SystemFaults;
use App\Services\Tasks\Details\Unreachable;
use App\Services\Tasks\FaultGroups;
use App\Services\Tasks\StartingTaskListSeeder;
use App\Services\Tasks\TaskListPathResolver;
use App\Services\Tasks\TaskListRecordResource;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\TaskListSummaries;
use App\Services\Tasks\TaskPathResolver;
use App\Services\Tasks\TaskRecordResource;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\TasksReferenceHolder;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\ReportedFaults;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskSettingNames;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The task lists part (docs/design.md QUE-1 to QUE-4, LOG-5, SLK-6, D155): work that needs a person, each
 * item there because of a fact and gone when the fact changes, never stored.
 *
 * Each task list is declared by the part that owns its fact, from that part's own service provider, through
 * {@see TaskListDeclarations}, which this part binds before any part boots. This part keeps what people set
 * on a task list (its roles and where it posts) and what they leave on an item (notes and takes); resolves
 * `taskListKey` and `taskId`; declares its settings and the summary it posts; marks the report of a
 * queued job's failed try so that the job shows once ({@see ReportedFaults}); moves its takes and notes
 * in a merge; says which transports its posts go by, so none is switched off under them (INT-15); and
 * schedules the summaries, tried each hour and posted once a day, and the posts of new
 * items.
 */
final class TasksServiceProvider extends ServiceProvider
{
    /**
     * Bind the declarations every part adds to, and the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(TaskListDeclarations::class);
        $this->app->singleton(TaskListSettings::class);
        $this->app->singleton(Tasks::class);
        $this->app->singleton(TaskListSummaries::class);
        $this->app->singleton(ReportedFaults::class);
        $this->app->singleton(CountedTasks::class);
        $this->app->singleton(FaultGroups::class);
        $this->app->singleton(GoneQuiet::class);
        $this->app->singleton(GuardianMissing::class);
        $this->app->singleton(MembersWithoutAccessYet::class);
        $this->app->singleton(StartingTaskListSeeder::class);
        $this->app->singleton(SystemFaults::class);
        $this->app->singleton(TaskListPathResolver::class);
        $this->app->singleton(TaskPathResolver::class);
        $this->app->singleton(VisibleTasks::class);
        $this->app->singleton(TasksReferenceHolder::class);
        $this->app->singleton(Unreachable::class);
        $this->app->singleton(TaskListRecordResource::class);
        $this->app->singleton(TaskRecordResource::class);
    }

    /**
     * Declare the settings, the summary and the post of a new item, resolve the path parameters and answer
     * their records for the check of a write's `If-Match`, hold the
     * part's references to people for a merge, and register and schedule the two posting jobs.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A resolution is named by its task list.
        $recordNames->addNamedBy(TaskResolution::class, AuditRecordNames::each(static fn (TaskResolution $resolution): string => $resolution->task_list_key->value));
        $recordNames->addThroughParent(TaskAssignment::class, TaskNote::class, TaskListDestination::class, TaskListRole::class);
        $this->app->make(AuditRecordNames::class)->add(TaskList::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (TaskSettingNames::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::OpsSettings);
        }
        $this->app->make(SettingChecks::class)->add(TaskSettingNames::FAULT_HOURS, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(TaskSettingNames::POSTS_PER_RUN, SettingChecks::atLeast(1));

        $this->app->make(PathParameterSchemas::class)->declare('taskListKey', 'The task list\'s key.', enum: TaskListKey::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('taskListKey', fn (): PathRecordResolver => $this->app->make(TaskListPathResolver::class));
        $paths->register('taskId', fn (): PathRecordResolver => $this->app->make(TaskPathResolver::class));
        $paths->registerResource(TaskListRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(TaskListRecordResource::class));
        $paths->registerResource(TaskRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(TaskRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(TasksReferenceHolder::class));
        // After the starting roles, which the permissions part's service provider, read first, makes on the same events.
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], MakeStartingTaskLists::class);
        Event::listen(JobExceptionOccurred::class, MarkFailedJobTries::class);
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->buildContextUsing(fn (\Throwable $failure): array => $this->app->make(ReportedFaults::class)->contextOf($failure));
            }
        });

        // Each post goes to the destinations people set on a task list, new work their transport takes on (INT-15, R213).
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            $taskLists = $plugin->recordId === null ? [] : $this->app->make(TaskListSettings::class)->postingAt($plugin->recordId);

            return $taskLists === [] ? null : 'The task lists '.implode(', ', $taskLists).' post to destinations at it; change where they post first.';
        });

        $catalogue = $this->app->make(NotificationCatalogue::class);
        $catalogue->declare(TaskListSummaries::notification());
        $catalogue->declare(TaskListSummaries::newItemNotification());
        $catalogue->declare(TaskListSummaries::moreItemsNotification());

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(PostTaskListSummaries::class);
        $jobs->register(PostNewTasks::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PostTaskListSummaries::class)->name(PostTaskListSummaries::key())->hourly();
            $schedule->job(PostNewTasks::class)->name(PostNewTasks::key())->everyMinute();
        });
    }
}
