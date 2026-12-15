<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Enums\InstructorPay\PersonEarningType;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestEnd;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Models\InstructorPay\PersonEarning;
use App\Models\Ledger\CreditVoid;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PersonEarningReader;
use App\Services\Sessions\SessionRules;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads reimbursement requests (docs/design.md PAY-74 to PAY-78, P6): one by its id, a page of them, the ones
 * that wait, the ones approved paid out whose line is owed, and the lines that void the lines of some and the
 * voids of their credits. Where a request stands is worked out each time: it waits while it has not ended, and
 * an approved one is voided while a `reimbursement` line names its line or a void takes its credit back.
 */
final readonly class ReimbursementRequestReader
{
    /**
     * @param  CursorPager  $pager  Pages the lists and seals their cursors.
     * @param  SessionRules  $rules  What a class is called.
     * @param  PersonEarningReader  $earnings  The lines owed.
     */
    public function __construct(private CursorPager $pager, private SessionRules $rules, private PersonEarningReader $earnings) {}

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
     * What a request was for, as a notice to a role names the request; null for a request that is not there.
     *
     * @param  string  $publicId  The request's id.
     */
    public function nameOf(string $publicId): ?string
    {
        return $this->find($publicId)?->description;
    }

    /**
     * The title of the class a request names; null for a request that names none.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public function classTitleOf(ReimbursementRequest $request): ?string
    {
        $session = $request->session_id === null ? null : Session::query()->whereKey($request->session_id)->first();

        return $session === null ? null : ($this->rules->of([$session])[$session->id]->title ?? null);
    }

    /**
     * One page of requests, the oldest first.
     *
     * @param  ?string  $personId  The person's public id; null for every one.
     * @param  ?string  $sessionId  The session's public id; null for every one.
     * @param  ?bool  $onSession  Only those that name a session, true, or that name none, false; null for both.
     * @param  ?ReimbursementMethod  $method  Only those paid back this way, as approved or else as asked; null for both.
     * @param  list<ReimbursementRequestState>  $states  Where they stand; empty for every state.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ReimbursementRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $sessionId, ?bool $onSession, ?ReimbursementMethod $method, array $states, PageRequest $page): Page|Refusal
    {
        $query = ReimbursementRequest::query()->orderBy('reimbursement_requests.id');
        if ($personId !== null) {
            $query->whereIn('reimbursement_requests.person_id', Person::query()->where('public_id', $personId)->select('id'));
        }
        if ($sessionId !== null) {
            $query->whereIn('reimbursement_requests.session_id', Session::query()->where('public_id', $sessionId)->select('id'));
        }
        if ($onSession !== null) {
            $onSession ? $query->whereNotNull('reimbursement_requests.session_id') : $query->whereNull('reimbursement_requests.session_id');
        }
        if ($method !== null) {
            $query->where(static function (Builder $way) use ($method): void {
                $approved = $method === ReimbursementMethod::Credit ? 'reimbursement_requests.credit_id' : 'reimbursement_requests.earning_id';
                $other = $method === ReimbursementMethod::Credit ? 'reimbursement_requests.earning_id' : 'reimbursement_requests.credit_id';
                $way->whereNotNull($approved)->orWhere(static fn (Builder $asked): Builder => $asked->whereNull($other)->where('reimbursement_requests.method', $method->value));
            });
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
     * @return array<int, PersonEarning> The negating line, by the row key of the line it voids; a line not voided is left out.
     */
    public function voidsOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $voids = [];
        foreach (PersonEarning::query()->where('type', PersonEarningType::Reimbursement->value)->whereIn('corrects_earning_id', $earningKeys)->get()->all() as $line) {
            $voids[(int) $line->corrects_earning_id] = $line;
        }

        return $voids;
    }

    /**
     * The requests approved paid out whose line is owed: not voided, not of nothing, and on no payment that
     * stands, the oldest first: those the treasurer's list Reimbursements holds beside the requests that wait.
     *
     * @return Builder<ReimbursementRequest>
     */
    public function owed(): Builder
    {
        return ReimbursementRequest::query()->whereIn('earning_id', $this->earnings->owed()->reorder()->select('id'))->orderBy('id');
    }

    /**
     * The void of the credit of each of some approved requests, in one statement.
     *
     * @param  list<int>  $creditKeys  The row keys of the requests' credits.
     * @return array<int, CreditVoid> By the row key of the credit it takes back; a credit not voided is left out.
     */
    public function creditVoidsOf(array $creditKeys): array
    {
        if ($creditKeys === []) {
            return [];
        }
        $voids = [];
        foreach (CreditVoid::query()->whereIn('credit_id', $creditKeys)->get()->all() as $void) {
            $voids[$void->credit_id] = $void;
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
        $voidedLines = PersonEarning::query()->where('type', PersonEarningType::Reimbursement->value)->whereNotNull('corrects_earning_id')->select('corrects_earning_id');
        $voidedCredits = CreditVoid::query()->select('credit_id');
        $voided = static fn (Builder $either): Builder => $either->whereIn('reimbursement_requests.earning_id', $voidedLines)->orWhereIn('reimbursement_requests.credit_id', $voidedCredits);
        $standing = static fn (Builder $either): Builder => $either
            ->where(static fn (Builder $line): Builder => $line->whereNotNull('reimbursement_requests.earning_id')->whereNotIn('reimbursement_requests.earning_id', $voidedLines))
            ->orWhere(static fn (Builder $credit): Builder => $credit->whereNotNull('reimbursement_requests.credit_id')->whereNotIn('reimbursement_requests.credit_id', $voidedCredits));

        return match ($state) {
            ReimbursementRequestState::Waiting => $query->whereNull('reimbursement_requests.ended_at'),
            ReimbursementRequestState::Approved => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Approved->value)->where($standing),
            ReimbursementRequestState::Voided => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Approved->value)->where($voided),
            ReimbursementRequestState::Declined => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Declined->value),
            ReimbursementRequestState::Withdrawn => $query->where('reimbursement_requests.ended_as', ReimbursementRequestEnd::Withdrawn->value),
        };
    }
}
