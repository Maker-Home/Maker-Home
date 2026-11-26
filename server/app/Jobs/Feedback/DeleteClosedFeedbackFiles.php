<?php

declare(strict_types=1);

namespace App\Jobs\Feedback;

use App\Contracts\SettingsReader;
use App\Services\Feedback\FeedbackReports;
use App\Support\Feedback\FeedbackSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Deletes the screenshot and the recording of each feedback report closed longer ago than the setting keeps
 * them (docs/design.md ADM-19); the reports stay. The feedback part's service provider schedules it daily;
 * it carries no data, so a run is the same whenever it comes. It is not a queued job: the scheduler runs it in
 * the tick, so the run row the tick writes is its own.
 */
final readonly class DeleteClosedFeedbackFiles
{
    /**
     * Delete them.
     *
     * @param  FeedbackReports  $reports  The reports.
     * @param  SettingsReader  $settings  How many days a closed report keeps its files.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \InvalidArgumentException When the setting holds fewer than one day, which its check refuses.
     */
    public function handle(FeedbackReports $reports, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(FeedbackSettings::FILE_KEEP_DAYS);
        if ($keepDays < 1) {
            throw new \InvalidArgumentException('A closed report keeps its files for a day at least.');
        }
        $deleted = $reports->deleteFilesClosedBefore(CarbonImmutable::instance($clock->now())->subDays($keepDays)->toDateTimeImmutable());
        $log->info('Closed feedback reports\' files deleted', ['deletedFiles' => $deleted, 'keepDays' => $keepDays]);
    }
}
