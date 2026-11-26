<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Enums\Feedback\FeedbackStatus;
use App\Enums\Feedback\FeedbackType;
use App\Models\Feedback\FeedbackReport;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Feedback reports as they stand (docs/design.md ADM-19): one by its id, the new ones, and the pages of the
 * list, newest first. It writes nothing.
 */
final readonly class FeedbackReportReader
{
    /**
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(private CursorPager $pager) {}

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
     * @param  ?int  $senderKey  Only reports this person sent, by row key; null for anyone's.
     * @param  PageRequest  $request  The page.
     * @return Page<FeedbackReport>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?FeedbackType $type, ?FeedbackStatus $status, ?string $page, ?int $senderKey, PageRequest $request): Page|Refusal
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
        if ($senderKey !== null) {
            $query->where('person_id', $senderKey);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<FeedbackReport>|Refusal */
        return $this->pager->page($paged, $request);
    }
}
