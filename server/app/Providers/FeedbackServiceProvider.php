<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\Feedback\ReadFeedbackReport;
use App\Http\Resources\Feedback\FeedbackReport as FeedbackReportResource;
use App\Jobs\Feedback\DeleteClosedFeedbackFiles;
use App\Models\Feedback\FeedbackReport;
use App\Services\Audit\AuditRecordNames;
use App\Services\Feedback\FeedbackFiles;
use App\Services\Feedback\FeedbackReportPathResolver;
use App\Services\Feedback\FeedbackReportReader;
use App\Services\Feedback\FeedbackReportReferenceHolder;
use App\Services\Feedback\FeedbackReportResources;
use App\Services\Feedback\FeedbackReports;
use App\Services\Feedback\FeedbackTaskList;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Feedback\FeedbackSettings;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Feedback (docs/design.md ADM-19): the reports a signed-in person sends with the Feedback button, and the
 * admins who read and close them.
 *
 * It resolves the path parameter `feedbackReportId`, declares the two purposes of a report's files, registers
 * its holder of references to people for a merge, declares the Feedback task list, the setting of whether the
 * Feedback button is drawn and the setting of how long a closed report keeps its files, and schedules the
 * daily job that deletes them.
 */
final class FeedbackServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(FeedbackReportResources::class);
        $this->app->singleton(FeedbackReportPathResolver::class);
        $this->app->singleton(FeedbackReportReader::class);
        $this->app->singleton(FeedbackReportReferenceHolder::class);
        $this->app->singleton(FeedbackReports::class);
        $this->app->singleton(FeedbackTaskList::class);
    }

    /**
     * Declare the part's path parameter with its record's answer, files, holder, task list, settings and job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(FeedbackReport::class);
        $this->app->make(PathRecords::class)->register('feedbackReportId', fn (): PathRecordResolver => $this->app->make(FeedbackReportPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('feedbackReportId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'feedbackReportId', FeedbackReport::class, ReadFeedbackReport::class, fn (FeedbackReport $report): FeedbackReportResource => $this->app->make(FeedbackReportResources::class)->of([$report])[0]));
        $this->app->make(FilePurposes::class)->declare(FeedbackFiles::screenshot());
        $this->app->make(FilePurposes::class)->declare(FeedbackFiles::video());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(FeedbackReportReferenceHolder::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::Feedback, 'Feedback', [TaskListKey::Feedback->startingRole()], fn (): TaskListReader => $this->app->make(FeedbackTaskList::class)));
        foreach (FeedbackSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::SysSettings);
        }
        $this->app->make(SettingChecks::class)->add(FeedbackSettings::FILE_KEEP_DAYS, SettingChecks::atLeast(1));
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(DeleteClosedFeedbackFiles::class)->daily();
        });
    }
}
