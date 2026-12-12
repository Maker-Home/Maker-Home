<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Contracts\NamedLock;
use App\Contracts\RateLimits\MadeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Feedback\FeedbackClose;
use App\Enums\Files\FileRefusalReason;
use App\Models\Feedback\FeedbackReport;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Backups\CheckoutVersion;
use App\Support\Feedback\FeedbackReportRefused;
use App\Support\Feedback\SentReport;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Feedback reports (docs/design.md ADM-19): the one place a report is stored, closed, reopened and deleted,
 * and its files deleted once it has been closed long enough. Every change runs in one transaction and goes
 * through the audit path.
 *
 * A report is stored under the lock of its sender's reports, so the id the page gave it is stored once for
 * each sender: a report sent again under that id stores nothing and is answered as the one stored, whoever
 * sent it first being the same person. Each report stored is counted against its sender's number an hour
 * ({@see RateLimitClass::FeedbackReport}). Its screenshot and recording are kept in the same transaction, so a
 * file refused for its type or size stores nothing at all.
 */
final readonly class FeedbackReports
{
    /** The lock of one sender's reports, before the person's row key. */
    private const string PERSON_LOCK = 'feedbackReports.person.';

    /** How long to wait for that lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  StoredFiles  $files  Keeps and deletes the screenshots and recordings.
     * @param  NamedLock  $locks  The lock of one sender's reports.
     * @param  MadeLimit  $made  Counts each report stored against its sender's number an hour.
     * @param  KeyColumns  $keyColumns  Writes who closed it.
     * @param  CheckoutVersion  $version  The commit the server runs.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private StoredFiles $files,
        private NamedLock $locks,
        private MadeLimit $made,
        private KeyColumns $keyColumns,
        private CheckoutVersion $version,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Store a report a person sent, with its screenshot and recording; or answer the one stored already under
     * the id the page gave it.
     *
     * @param  Person  $sender  Who sent it.
     * @param  SentReport  $report  The report as the page sent it.
     * @param  ?\SplFileObject  $screenshot  The screenshot; null for none.
     * @param  ?\SplFileObject  $video  The recording; null for none.
     * @return array{0: FeedbackReport, 1: bool}|Refusal The report, and whether it was stored now. A refusal with
     *                                                   code `attachmentTooLarge` or `attachmentRefused`, naming
     *                                                   `screenshot` or `video`, for a file too large or of a
     *                                                   type not taken, or `unavailable` when no storage plugin
     *                                                   can take a file now.
     *
     * @throws \RuntimeException When another report of the person did not finish in time.
     */
    public function receive(Person $sender, SentReport $report, ?\SplFileObject $screenshot, ?\SplFileObject $video): array|Refusal
    {
        if ($screenshot !== null) {
            $measured = new PictureMeasure(FeedbackFiles::SCREENSHOT_MAX_BYTES, FeedbackFiles::SCREENSHOT_MAX_PIXELS, FeedbackFiles::SCREENSHOT_MAX_PIXELS)->of($screenshot);
            if ($measured instanceof FileRefused) {
                return self::fileRefusal('screenshot', $measured);
            }
        }
        try {
            return $this->connections->connection()->transaction(function () use ($sender, $report, $screenshot, $video): array {
                if (! $this->locks->acquireForTransaction(self::PERSON_LOCK.$sender->id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                    throw new \RuntimeException('Another feedback report of the person did not finish in time.');
                }
                $stored = FeedbackReport::query()->where('person_id', $sender->id)->where('report_uuid', $report->id)->first();
                if ($stored !== null) {
                    return [$stored, false];
                }
                $made = new FeedbackReport([
                    'person_id' => $sender->id,
                    'report_uuid' => $report->id,
                    'type' => $report->type,
                    'message' => $report->message,
                    'url' => $report->url,
                    'title' => $report->title,
                    'referrer' => $report->referrer,
                    'widget_version' => $report->widgetVersion,
                    'opened_at' => CarbonImmutable::instance($report->openedAt),
                    'sent_at' => CarbonImmutable::instance($report->sentAt),
                    'page_release' => $report->release,
                    'client' => $report->client,
                    'errors' => $report->errors,
                    'requests' => $report->requests,
                    'pages' => $report->pages,
                    'attachments' => $report->attachments,
                    'release' => $this->version->commit(),
                ]);
                $made->save();
                $this->keep(FeedbackFiles::SCREENSHOT, 'screenshot', $made, $screenshot);
                $this->keep(FeedbackFiles::VIDEO, 'video', $made, $video);
                $this->made->countMade(RateLimitClass::FeedbackReport, $sender->publicId());
                $this->log->info('A feedback report was stored', ['feedbackReportId' => $made->public_id, 'type' => $made->type->value]);

                return [$made, true];
            });
        } catch (FeedbackReportRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Close a report as done or declined. One closed the same way already is answered as it stands.
     *
     * @param  FeedbackReport  $report  The report.
     * @param  FeedbackClose  $as  How.
     * @param  ActedBy  $by  Who closes it.
     * @return FeedbackReport|Refusal A refusal with code `reportClosed` for one closed the other way.
     */
    public function close(FeedbackReport $report, FeedbackClose $as, ActedBy $by): FeedbackReport|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($report, $as, $by): FeedbackReport|Refusal {
            $locked = FeedbackReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            if ($locked->closed_as === $as) {
                return $locked;
            }
            if ($locked->closed_as !== null) {
                return new Refusal(RefusalCode::ReportClosed, 'This report is closed already. Reopen it first.', 'The report is closed as '.$locked->closed_as->value.'; reopen it before closing it another way.');
            }
            $locked->closed_at = CarbonImmutable::instance($this->clock->now());
            $locked->closed_as = $as;
            $locked->fill($this->keyColumns->columns($by, 'feedback_reports', 'closed'));
            $locked->save();
            $this->log->info('A feedback report was closed', ['feedbackReportId' => $locked->public_id, 'as' => $as->value]);

            return $locked;
        });
    }

    /**
     * Reopen a closed report, so it is new again. One that is new is answered as it stands.
     *
     * @param  FeedbackReport  $report  The report.
     */
    public function reopen(FeedbackReport $report): FeedbackReport
    {
        return $this->connections->connection()->transaction(function () use ($report): FeedbackReport {
            $locked = FeedbackReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            if ($locked->closed_as === null) {
                return $locked;
            }
            $locked->closed_at = null;
            $locked->closed_as = null;
            $locked->closed_by_person_id = null;
            $locked->closed_by_integration_key_id = null;
            $locked->save();
            $this->log->info('A feedback report was reopened', ['feedbackReportId' => $locked->public_id]);

            return $locked;
        });
    }

    /**
     * Delete a report with its screenshot and recording.
     *
     * @param  FeedbackReport  $report  The report.
     */
    public function delete(FeedbackReport $report): void
    {
        $this->connections->connection()->transaction(function () use ($report): void {
            $locked = FeedbackReport::query()->whereKey($report->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $this->files->removeAllOf(FeedbackFiles::SCREENSHOT, $locked);
            $this->files->removeAllOf(FeedbackFiles::VIDEO, $locked);
            $locked->delete();
            $this->log->info('A feedback report was deleted', ['feedbackReportId' => $locked->public_id]);
        });
    }

    /**
     * Delete the screenshot and the recording of every report closed before a moment, each report in a
     * transaction of its own, asked again under its lock. The reports stay.
     *
     * @param  \DateTimeImmutable  $closedBefore  The moment.
     * @return int How many files were deleted.
     */
    public function deleteFilesClosedBefore(\DateTimeImmutable $closedBefore): int
    {
        $deleted = 0;
        FeedbackReport::query()->whereNotNull('closed_at')->where('closed_at', '<', $closedBefore)->orderBy('id')->select('id')
            ->chunkById(500, function (iterable $reports) use ($closedBefore, &$deleted): void {
                $keys = [];
                foreach ($reports as $report) {
                    $keys[] = (int) $report->getKey();
                }
                $holding = array_keys($this->files->holders(FeedbackFiles::SCREENSHOT, $keys) + $this->files->holders(FeedbackFiles::VIDEO, $keys));
                foreach ($holding as $key) {
                    $deleted += $this->connections->connection()->transaction(function () use ($key, $closedBefore): int {
                        $locked = FeedbackReport::query()->whereKey($key)->lockForUpdate()->first();
                        if ($locked === null || $locked->closed_at === null || $locked->closed_at->toDateTimeImmutable() >= $closedBefore) {
                            return 0;
                        }

                        return $this->files->removeAllOf(FeedbackFiles::SCREENSHOT, $locked) + $this->files->removeAllOf(FeedbackFiles::VIDEO, $locked);
                    });
                }
            });

        return $deleted;
    }

    /**
     * Keep one file of a report, inside the transaction that stores it; a file refused undoes the whole of it.
     *
     * @param  string  $purpose  The file's purpose.
     * @param  string  $part  The part of the request it came in, as a refusal names it.
     * @param  FeedbackReport  $report  The report, saved.
     * @param  ?\SplFileObject  $file  The file; null for none.
     *
     * @throws FeedbackReportRefused When the file is refused, or no storage plugin can take it now.
     */
    private function keep(string $purpose, string $part, FeedbackReport $report, ?\SplFileObject $file): void
    {
        if ($file === null) {
            return;
        }
        $kept = $this->files->keep($purpose, $report, $file);
        if ($kept instanceof FileRefused) {
            throw new FeedbackReportRefused(self::fileRefusal($part, $kept));
        }
        if (! $kept instanceof StoredFile) {
            throw new FeedbackReportRefused($kept);
        }
    }

    /**
     * The refusal of a file refused for its size or its type.
     *
     * @param  string  $part  `screenshot` or `video`.
     * @param  FileRefused  $refused  Why.
     */
    private static function fileRefusal(string $part, FileRefused $refused): Refusal
    {
        $what = $part === 'screenshot' ? 'screenshot' : 'recording';
        if ($refused->reason === FileRefusalReason::TooLarge) {
            $most = $part === 'screenshot' ? '5 MB and 8,192 pixels on a side' : '12 MB';

            return new Refusal(RefusalCode::AttachmentTooLarge, "The {$what} is larger than a report takes: at most {$most}.", "The {$part} was refused: {$refused->reason->value}.", [$part => "The {$what} is too large."]);
        }
        $types = $part === 'screenshot' ? 'a PNG, JPEG or WebP picture' : 'a WebM or MP4 video';

        return new Refusal(RefusalCode::AttachmentRefused, "The {$what} can't be sent: a report takes {$types}.", "The {$part} was refused: {$refused->reason->value}.", [$part => "The {$what} is not a type a report takes."]);
    }
}
