<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\InstructorEarningQuestion;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * Reads what instructors earned (docs/design.md INS-4, INS-5, INS-6, INS-7, P6): one line by its id, a
 * page of lines, the lines that wait for approval, the lines owed and the lines questioned. An earning's
 * status is worked out from its approval and its payments each time: waiting while it has no approval,
 * approved once it has one, and paid while it is on a payment that is not voided. A line is questioned
 * while a question of its instructor's waits for the treasurer's answer. While the migration that adds the
 * tables is pending, there are none; while the one that adds the payments is pending, none is paid; while
 * the one that adds the questions is pending, none is questioned.
 */
final readonly class InstructorEarningReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  CursorPager  $pager  Pages the lists and seals their cursors.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private CursorPager $pager,
    ) {}

    /**
     * One line, by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?InstructorEarning
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }

        return InstructorEarning::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of lines, the oldest first; the lines questioned, the latest question first.
     *
     * @param  ?string  $personId  The instructor's public id; null for every one.
     * @param  ?string  $eventId  The class's public id; null for every one.
     * @param  ?InstructorEarningStatus  $status  Their status; null for every one.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?bool  $questioned  True for only the lines with a question without an answer, false for only the others; null for both.
     * @return Page<InstructorEarning>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $eventId, ?InstructorEarningStatus $status, PageRequest $page, ?bool $questioned = null): Page|Refusal
    {
        if (! $this->tables->earningsAreThere()) {
            return new Page([], null);
        }
        $questionsThere = $this->tables->questionsAreThere();
        if ($questioned === true && ! $questionsThere) {
            return new Page([], null);
        }
        $query = InstructorEarning::query();
        if ($questioned === true) {
            // One question at most waits for its answer on a line, so the join gives each line once.
            $query->join('instructor_earning_questions', static function (JoinClause $join): void {
                $join->on('instructor_earning_questions.instructor_earning_id', '=', 'instructor_earnings.id')->whereNull('instructor_earning_questions.answered_at');
            })->select(['instructor_earnings.*', 'instructor_earning_questions.id as open_question_id'])->orderByDesc('open_question_id');
        } else {
            $query->orderBy('instructor_earnings.id');
        }
        if ($questioned === false && $questionsThere) {
            $query->whereNotIn('instructor_earnings.id', $this->questionedLines());
        }
        if ($personId !== null) {
            $query->whereIn('instructor_earnings.person_id', Person::query()->where('public_id', $personId)->select('id'));
        }
        if ($eventId !== null) {
            $query->whereIn('instructor_earnings.event_id', Event::query()->where('public_id', $eventId)->select('id'));
        }
        if ($status !== null) {
            $this->ofStatus($query, $status);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<InstructorEarning>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The lines that wait for approval, the oldest first.
     *
     * @return Builder<InstructorEarning>
     */
    public function waiting(): Builder
    {
        return InstructorEarning::query()->whereNotIn('id', InstructorEarningApproval::query()->select('instructor_earning_id'))->orderBy('id');
    }

    /**
     * The approved lines on no payment that stands whose amount is not nothing, the oldest first: what is
     * owed to instructors and not paid yet. A line of nothing is never owed, and one below nothing, a
     * correction after a payment, is owed back and netted against the others.
     *
     * @return Builder<InstructorEarning>
     */
    public function owed(): Builder
    {
        $query = InstructorEarning::query()->whereIn('id', InstructorEarningApproval::query()->select('instructor_earning_id'))->where('amount', '<>', 0)->orderBy('id');
        if ($this->tables->paymentsAreThere()) {
            $query->whereNotIn('id', $this->paidLines());
        }

        return $query;
    }

    /**
     * The lines that wait for approval, the lines owed and the lines questioned, each once, the oldest
     * first: the queue of instructor pay.
     *
     * @return Builder<InstructorEarning>
     */
    public function waitingOrOwed(): Builder
    {
        $paid = $this->tables->paymentsAreThere() ? $this->paidLines() : null;
        $questioned = $this->tables->questionsAreThere() ? $this->questionedLines() : null;

        return InstructorEarning::query()->where(static function (Builder $either) use ($paid, $questioned): void {
            $approved = InstructorEarningApproval::query()->select('instructor_earning_id');
            $either->whereNotIn('id', $approved)->orWhere(static function (Builder $owed) use ($paid): void {
                $owed->where('amount', '<>', 0);
                if ($paid !== null) {
                    $owed->whereNotIn('id', $paid);
                }
            });
            if ($questioned !== null) {
                $either->orWhereIn('id', $questioned);
            }
        })->orderBy('id');
    }

    /**
     * The latest question of each of some lines, answered or not, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, InstructorEarningQuestion> By the line's row key; a line never questioned is left out.
     */
    public function latestQuestionsOf(array $earningKeys): array
    {
        if ($earningKeys === [] || ! $this->tables->questionsAreThere()) {
            return [];
        }
        $latest = InstructorEarningQuestion::query()->whereIn('instructor_earning_id', $earningKeys)->groupBy('instructor_earning_id')->selectRaw('max(id)');
        $questions = [];
        foreach (InstructorEarningQuestion::query()->whereIn('id', $latest)->get()->all() as $question) {
            $questions[$question->instructor_earning_id] = $question;
        }

        return $questions;
    }

    /**
     * The question without an answer of each of some lines, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, InstructorEarningQuestion> By the line's row key; a line not questioned is left out.
     */
    public function openQuestionsOf(array $earningKeys): array
    {
        if ($earningKeys === [] || ! $this->tables->questionsAreThere()) {
            return [];
        }
        $questions = [];
        foreach (InstructorEarningQuestion::query()->whereIn('instructor_earning_id', $earningKeys)->whereNull('answered_at')->get()->all() as $question) {
            $questions[$question->instructor_earning_id] = $question;
        }

        return $questions;
    }

    /**
     * The payment that stands of each of some lines that are paid, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, InstructorPayment> By the line's row key; a line on none is left out.
     */
    public function paymentsOf(array $earningKeys): array
    {
        if ($earningKeys === [] || ! $this->tables->paymentsAreThere()) {
            return [];
        }
        $payments = [];
        $rows = InstructorPayment::query()
            ->join('instructor_payment_lines', 'instructor_payment_lines.instructor_payment_id', '=', 'instructor_payments.id')
            ->whereIn('instructor_payment_lines.instructor_earning_id', $earningKeys)
            ->whereNotIn('instructor_payments.id', InstructorPaymentVoid::query()->select('instructor_payment_id'))
            ->select(['instructor_payments.*', 'instructor_payment_lines.instructor_earning_id as paid_earning_id'])
            ->get()->all();
        foreach ($rows as $payment) {
            $payments[(int) $payment->getAttribute('paid_earning_id')] = $payment;
        }

        return $payments;
    }

    /**
     * The approved of some lines, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return list<int> The row keys of those approved.
     */
    public function approvedOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), InstructorEarningApproval::query()->whereIn('instructor_earning_id', $earningKeys)->pluck('instructor_earning_id')->all()));
    }

    /**
     * Some lines by their row keys, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, InstructorEarning> By row key.
     */
    public function correctedOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $lines = [];
        foreach (InstructorEarning::query()->whereKey($earningKeys)->get()->all() as $line) {
            $lines[$line->id] = $line;
        }

        return $lines;
    }

    /**
     * Narrow a query of lines to one status.
     *
     * @param  Builder<InstructorEarning>  $query  The query.
     * @param  InstructorEarningStatus  $status  The status.
     */
    private function ofStatus(Builder $query, InstructorEarningStatus $status): void
    {
        $approved = InstructorEarningApproval::query()->select('instructor_earning_id');
        $paymentsThere = $this->tables->paymentsAreThere();
        $id = 'instructor_earnings.id';
        match ($status) {
            InstructorEarningStatus::Waiting => $query->whereNotIn($id, $approved),
            InstructorEarningStatus::Approved => $paymentsThere ? $query->whereIn($id, $approved)->whereNotIn($id, $this->paidLines()) : $query->whereIn($id, $approved),
            InstructorEarningStatus::Paid => $paymentsThere ? $query->whereIn($id, $this->paidLines()) : $query->whereRaw('false'),
        };
    }

    /**
     * The row keys of the lines with a question without an answer, as a query to filter by.
     *
     * @return Builder<InstructorEarningQuestion>
     */
    private function questionedLines(): Builder
    {
        return InstructorEarningQuestion::query()->whereNull('answered_at')->select('instructor_earning_id');
    }

    /**
     * The row keys of the lines on a payment that is not voided, as a query to filter by.
     *
     * @return Builder<InstructorPaymentLine>
     */
    private function paidLines(): Builder
    {
        return InstructorPaymentLine::query()->whereNotIn('instructor_payment_id', InstructorPaymentVoid::query()->select('instructor_payment_id'))->select('instructor_earning_id');
    }
}
