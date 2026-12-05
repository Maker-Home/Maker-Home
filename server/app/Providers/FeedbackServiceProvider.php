<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Http\Controllers\Api\Feedback\ReadFeedbackReport;
use App\Http\Resources\Feedback\FeedbackReport as FeedbackReportAnswer;
use App\Jobs\Feedback\DeleteClosedFeedbackFiles;
use App\Models\Feedback\FeedbackReport;
use App\Services\Feedback\FeedbackFiles;
use App\Services\Feedback\FeedbackQueue;
use App\Services\Feedback\FeedbackReportAnswers;
use App\Services\Feedback\FeedbackReportPathResolver;
use App\Services\Feedback\FeedbackReportReferenceHolder;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Feedback\FeedbackSettings;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Feedback (docs/design.md ADM-19): the reports a signed-in person sends with the Feedback button, and the
 * admins who read and close them.
 *
 * It resolves the path parameter `feedbackReportId`, declares the two purposes of a report's files, registers
 * its holder of references to people for a merge, declares the Feedback queue, the setting of whether the
 * Feedback button is drawn and the setting of how long a closed report keeps its files, and schedules the
 * daily job that deletes them.
 */
final class FeedbackServiceProvider extends ServiceProvider
{
    /**
     * Declare the part's path parameter with its record's answer, files, holder, queue, settings and job.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('feedbackReportId', fn (): PathRecordResolver => $this->app->make(FeedbackReportPathResolver::class));
        $this->app->make(PathRecords::class)->registerAnswer('feedbackReportId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'feedbackReportId', FeedbackReport::class, ReadFeedbackReport::class, fn (FeedbackReport $report): FeedbackReportAnswer => $this->app->make(FeedbackReportAnswers::class)->of([$report])[0]));
        $this->app->make(FilePurposes::class)->declare(FeedbackFiles::screenshot());
        $this->app->make(FilePurposes::class)->declare(FeedbackFiles::video());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(FeedbackReportReferenceHolder::class));
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::Feedback, 'Feedback', [QueueKey::Feedback->startingRole()], fn (): QueueReader => $this->app->make(FeedbackQueue::class)));
        foreach (FeedbackSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(FeedbackSettings::FILE_KEEP_DAYS, SettingChecks::atLeast(1));
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(DeleteClosedFeedbackFiles::class)->daily();
        });
    }
}
