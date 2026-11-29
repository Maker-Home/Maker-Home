<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Feedback\FeedbackCaptureSurface;
use App\Enums\Feedback\FeedbackStatus;
use App\Http\Resources\Feedback\FeedbackClient;
use App\Http\Resources\Feedback\FeedbackError;
use App\Http\Resources\Feedback\FeedbackFile;
use App\Http\Resources\Feedback\FeedbackNetworkRequest;
use App\Http\Resources\Feedback\FeedbackPage;
use App\Http\Resources\Feedback\FeedbackReport as FeedbackReportAnswer;
use App\Http\Resources\Feedback\FeedbackSize;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Feedback\FeedbackReport;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;

/**
 * The answers of feedback reports (docs/design.md ADM-19): each with its sender, its status and its files,
 * for a page in three statements however many reports it holds: their senders, their screenshots and their
 * recordings. A report is given whole to whoever may read it: the permission to view feedback reports gives
 * the sender's name and id, whatever else the caller may see of that person.
 */
final readonly class FeedbackReportAnswers
{
    /**
     * @param  StoredFiles  $files  The screenshots and recordings.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * The answers for reports, in the order given.
     *
     * @param  list<FeedbackReport>  $reports  The reports.
     * @return list<FeedbackReportAnswer>
     */
    public function of(array $reports): array
    {
        if ($reports === []) {
            return [];
        }
        $keys = array_map(static fn (FeedbackReport $report): int => $report->id, $reports);
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (FeedbackReport $report): int => $report->person_id, $reports))))->get()->keyBy('id')->all();
        $screenshots = $this->files->ofOwners(FeedbackFiles::SCREENSHOT, $keys);
        $videos = $this->files->ofOwners(FeedbackFiles::VIDEO, $keys);

        return array_map(static function (FeedbackReport $report) use ($people, $screenshots, $videos): FeedbackReportAnswer {
            $sender = $people[$report->person_id] ?? null;

            return new FeedbackReportAnswer(
                $report->publicId(),
                $report->type,
                FeedbackStatus::of($report->closed_as),
                $report->message,
                $sender instanceof Person ? PersonSummary::of($sender, [VisibilityClass::Name]) : null,
                $report->created_at,
                $report->release,
                $report->url,
                $report->title,
                $report->referrer,
                $report->widget_version,
                $report->opened_at,
                $report->sent_at,
                $report->page_release,
                FeedbackClient::of($report->client),
                array_map(static fn (array $error): FeedbackError => FeedbackError::of($error), $report->errors),
                array_map(static fn (array $request): FeedbackNetworkRequest => FeedbackNetworkRequest::of($request), $report->requests),
                array_map(static fn (array $page): FeedbackPage => FeedbackPage::of($page), $report->pages),
                self::file($screenshots[$report->id][0] ?? null, $report->attachments['screenshot'] ?? []),
                self::file($videos[$report->id][0] ?? null, $report->attachments['video'] ?? []),
                $report->closed_at,
            );
        }, $reports);
    }

    /**
     * A file's answer; null where there is no file.
     *
     * @param  ?StoredFile  $stored  The file kept.
     * @param  array<string, mixed>  $said  What the page said of it.
     */
    private static function file(?StoredFile $stored, array $said): ?FeedbackFile
    {
        if ($stored === null) {
            return null;
        }
        $surface = $said['surface'] ?? null;

        return new FeedbackFile(
            $stored->file_type->mediaType(),
            $stored->size_bytes,
            FeedbackSize::of($said['size'] ?? null),
            is_int($said['ms'] ?? null) ? $said['ms'] : null,
            is_string($surface) ? FeedbackCaptureSurface::tryFrom($surface) : null,
        );
    }
}
