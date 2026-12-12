<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Feedback\FeedbackReport;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The Feedback task list (docs/design.md ADM-19, QUE-2, QUE-3): each report while it is new, about the person who
 * sent it, since it arrived, oldest first. It leaves by itself when it is closed or deleted; nothing is
 * stored to say it is in the task list. A page is read in two statements however many reports it holds: the
 * reports and their senders.
 */
final readonly class FeedbackTaskList implements TaskListReader
{
    /**
     * @param  FeedbackReportReader  $reader  The reports.
     */
    public function __construct(private FeedbackReportReader $reader) {}

    /**
     * Every new report.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values($this->reader->new()->get()->all()));
    }

    /**
     * How many reports are new.
     */
    #[\Override]
    public function count(): int
    {
        return $this->reader->new()->count();
    }

    /**
     * One report, while it is new.
     *
     * @param  PublicId  $recordId  The report's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails(array_values($this->reader->new()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The items of some reports, with their senders read in one statement.
     *
     * @param  list<FeedbackReport>  $reports  The reports.
     * @return list<TaskDetails>
     */
    private function getDetails(array $reports): array
    {
        if ($reports === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (FeedbackReport $report): int => $report->person_id, $reports))))->get()->keyBy('id');
        $items = [];
        foreach ($reports as $report) {
            $person = $people->get($report->person_id);
            $items[] = new TaskDetails(TaskRecordType::FeedbackReport, $report->publicId(), $person instanceof Person ? $person : null, $report->created_at->toDateTimeImmutable());
        }

        return $items;
    }
}
