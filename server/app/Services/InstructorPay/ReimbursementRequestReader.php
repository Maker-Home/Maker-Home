<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\InstructorPay\ReimbursementRequestEnd;
use App\Enums\InstructorPay\ReimbursementRequestState;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads reimbursement requests (docs/design.md INS-9 to INS-12, P6): one by its id, a page of them, the ones
 * that wait, and the lines that void the lines of some. Where a request stands is worked out each time: it
 * waits while it has not ended, and an approved one is voided while a `reimbursement` line names its line.
 */
final readonly class ReimbursementRequestReader
{
    /**
     * @param  CursorPager  $pager  Pages the lists and seals their cursors.
     * @param  EventRules  $rules  What a class is called.
     */
    public function __construct(private CursorPager $pager, private EventRules $rules) {}

    /**
     * One request, by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?ReimbursementRequest
    {
        return ReimbursementRequest::query()->where('public_id', $publicId)->first();
    }

    /**
     * The title of the class a request is for, as a notice to a role names the request; null for a request that
     * is not there.
     *
     * @param  string  $publicId  The request's id.
     */
    public function classTitleOf(string $publicId): ?string
    {
        $request = $this->find($publicId);
        $event = $request === null ? null : Event::query()->whereKey($request->event_id)->first();

        return $event === null ? null : ($this->rules->of([$event])[$event->id]->title ?? null);
    }

    /**
     * One page of requests, the oldest first.
     *
     * @param  ?string  $personId  The instructor's public id; null for every one.
     * @param  ?string  $eventId  The class's public id; null for every one.
     * @param  list<ReimbursementRequestState>  $states  Where they stand; empty for every state.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ReimbursementRequest>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $eventId, array $states, PageRequest $page): Page|Refusal
    {
        $query = ReimbursementRequest::query()->orderBy('reimbursement_requests.id');
        if ($personId !== null) {
            $query->whereIn('reimbursement_requests.person_id', Person::query()->where('public_id', $personId)->select('id'));
        }
        if ($eventId !== null) {
            $query->whereIn('reimbursement_requests.event_id', Event::query()->where('public_id', $eventId)->select('id'));
        }
        if ($states !== []) {
            $query->where(function (Builder $either) use ($states): void {
                foreach ($states as $state) {
                    $either->orWhere(fn (Builder $one): Builder => $this->ofState($one, $state));
                }
            });
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<ReimbursementRequest>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The requests that wait, the oldest first.
     *
     * @return Builder<ReimbursementRequest>
     */
    public function waiting(): Builder
    {
        return ReimbursementRequest::query()->whereNull('ended_at')->orderBy('id');
    }

    /**
     * The requests that waited at a moment, made by then and not ended by then, the oldest first (REP-2).
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Builder<ReimbursementRequest>
     */
    public function waitingAt(\DateTimeImmutable $at): Builder
    {
        $moment = $at->format('Y-m-d H:i:s.uP');

        return ReimbursementRequest::query()->where('created_at', '<=', $moment)->where(static function (Builder $open) use ($moment): void {
            $open->whereNull('ended_at')->orWhere('ended_at', '>', $moment);
        })->orderBy('id');
    }

    /**
     * The line that voids the line of each of some approved requests, in one statement.
     *
     * @param  list<int>  $earningKeys  The row keys of the requests' lines.
     * @return array<int, InstructorEarning> The negating line, by the row key of the line it voids; a line not voided is left out.
     */
    public function voidsOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $voids = [];
        foreach (InstructorEarning::query()->where('type', InstructorEarningType::Reimbursement->value)->whereIn('corrects_earning_id', $earningKeys)->get()->all() as $line) {
            $voids[(int) $line->corrects_earning_id] = $line;
        }

        return $voids;
    }

    /**
     * Narrow a query of requests to one state.
     *
     * @param  Builder<ReimbursementRequest>  $query  The query.
     * @param  ReimbursementRequestState  $state  The state.
     * @return Builder<ReimbursementRequest>
     */
    private function ofState(Builder $query, ReimbursementRequestState $state): Builder
    {
        $voided = InstructorEarning::query()->where('type', InstructorEarningType::Reimbursement->value)->whereNotNull('corrects_earning_id')->select('corrects_earning_id');

        return match ($state) {
            ReimbursementRequestState::Waiting => $query->whereNull('reimbursement_requests.ended_at'),
            ReimbursementRequestState::Approved => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Approved->value)->whereNotIn('reimbursement_requests.earning_id', $voided),
            ReimbursementRequestState::Voided => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Approved->value)->whereIn('reimbursement_requests.earning_id', $voided),
            ReimbursementRequestState::Declined => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Declined->value),
            ReimbursementRequestState::Withdrawn => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Withdrawn->value),
        };
    }
}
