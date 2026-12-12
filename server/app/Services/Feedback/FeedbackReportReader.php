<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Contracts\People\PersonRepository;
use App\Enums\Feedback\FeedbackStatus;
use App\Enums\Feedback\FeedbackType;
use App\Models\Feedback\FeedbackReport;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Feedback reports as they stand (docs/design.md ADM-19): one by its id, the new ones, the pages of the list,
 * newest first, and a report's neighbors in that list. It writes nothing.
 */
final readonly class FeedbackReportReader
{
    /**
     * @param  CursorPager  $pager  Pages the list.
     * @param  PersonRepository  $people  The sender a filter names.
     */
    public function __construct(private CursorPager $pager, private PersonRepository $people) {}

    /**
     * A report by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?FeedbackReport
    {
        return FeedbackReport::query()->where('public_id', $publicId)->first();
    }

    /**
     * The reports that are new, oldest first.
     *
     * @return Builder<FeedbackReport>
     */
    public function new(): Builder
    {
        return FeedbackReport::query()->whereNull('closed_at')->orderBy('id');
    }

    /**
     * One page of the reports, newest first.
     *
     * @param  ?FeedbackType  $type  Only reports of this type; null for any.
     * @param  ?FeedbackStatus  $status  Only reports that stand so; null for any.
     * @param  ?string  $page  Only reports sent from a page whose address holds this text, in any case; null for any.
     * @param  ?string  $senderId  Only reports this person sent, by public id, none where it names nobody; null for anyone's.
     * @param  PageRequest  $request  The page.
     * @return Page<FeedbackReport>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?FeedbackType $type, ?FeedbackStatus $status, ?string $page, ?string $senderId, PageRequest $request): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->listQuery($type, $status, $page, $senderId);

        /** @var Page<FeedbackReport>|Refusal */
        return $this->pager->page($paged, $request);
    }

    /**
     * A report's neighbors in the list as the same filters keep it, read from the same query as a page of it
     * ({@see self::page()}): the reports on either side of it, its place and the total. A report the filters
     * do not keep keeps its place by its row key and is answered as not in the list.
     *
     * @param  FeedbackReport  $report  The report.
     * @param  ?FeedbackType  $type  Only reports of this type; null for any.
     * @param  ?FeedbackStatus  $status  Only reports that stand so; null for any.
     * @param  ?string  $page  Only reports sent from a page whose address holds this text, in any case; null for any.
     * @param  ?string  $senderId  Only reports this person sent, by public id, none where it names nobody; null for anyone's.
     * @return Neighbors<FeedbackReport>
     */
    public function neighbors(FeedbackReport $report, ?FeedbackType $type, ?FeedbackStatus $status, ?string $page, ?string $senderId): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($type, $status, $page, $senderId);

        /** @var Neighbors<FeedbackReport> */
        return $this->pager->neighbors($query, $report);
    }

    /**
     * The list of reports under its filters, as a page of it and a report's neighbors both read it: newest
     * first by row key, which holds no null and makes the order total.
     *
     * @param  ?FeedbackType  $type  Only reports of this type; null for any.
     * @param  ?FeedbackStatus  $status  Only reports that stand so; null for any.
     * @param  ?string  $page  Only reports sent from a page whose address holds this text, in any case; null for any.
     * @param  ?string  $senderId  Only reports this person sent, by public id, none where it names nobody; null for anyone's.
     * @return Builder<FeedbackReport>
     */
    private function listQuery(?FeedbackType $type, ?FeedbackStatus $status, ?string $page, ?string $senderId): Builder
    {
        $query = FeedbackReport::query()->orderByDesc('id');
        if ($type !== null) {
            $query->where('type', $type->value);
        }
        match ($status) {
            null => null,
            FeedbackStatus::New => $query->whereNull('closed_at'),
            default => $query->where('closed_as', $status->value),
        };
        if ($page !== null) {
            $query->where('url', 'ilike', '%'.addcslashes($page, '\\%_').'%');
        }
        if ($senderId !== null) {
            $query->where('person_id', $this->people->find($senderId)->id ?? 0);
        }

        return $query;
    }
}
