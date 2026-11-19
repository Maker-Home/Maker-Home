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
use App\Services\IntegrationKeys\KeyColumns;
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
     * @param  KeyColumns  $keyColumns  Whether an approval keeps the key that gave it yet.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private CursorPager $pager,
        private KeyColumns $keyColumns,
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
     * The integration key that approved each of some lines that a key approved, in one statement; none while
     * the column that keeps it is not there yet.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, int> The key's row key, by the line's row key.
     */
    public function approvingKeysOf(array $earningKeys): array
    {
        if ($earningKeys === [] || ! $this->keyColumns->isThere('instructor_earning_approvals.approved_by_integration_key_id')) {
            return [];
        }
        $keys = [];
        foreach (InstructorEarningApproval::query()->whereIn('instructor_earning_id', $earningKeys)->whereNotNull('approved_by_integration_key_id')->get(['instructor_earning_id', 'approved_by_integration_key_id'])->all() as $approval) {
            $keys[$approval->instructor_earning_id] = (int) $approval->approved_by_integration_key_id;
        }

        return $keys;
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
     * The lines on file at a moment of one status as it stood then, the oldest first (docs/design.md
     * REP-2): a line counts from when it was made, an approval from when it was given, and a payment from
     * the day it was paid and only once it was recorded, until a void recorded by then.
     *
     * @param  InstructorEarningStatus  $status  The status.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  string  $day  The day the moment falls on, `Y-m-d`, in the organization's time zone.
     * @return Builder<InstructorEarning>
     */
    public function ofStatusAt(InstructorEarningStatus $status, \DateTimeImmutable $at, string $day): Builder
    {
        $query = InstructorEarning::query()->where('created_at', '<=', self::momentText($at))->orderBy('id');
        $this->ofStatus($query, $status, $at, $day);

        return $query;
    }

    /**
     * The status of each of some lines at a moment, as {@see ofStatusAt()} reads it, in two statements.
     *
     * @param  list<int>  $earningKeys  The lines' row keys, each on file by then.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  string  $day  The day the moment falls on, `Y-m-d`.
     * @return array<int, InstructorEarningStatus> By the lines' row keys, every one given.
     */
    public function statusesAt(array $earningKeys, \DateTimeImmutable $at, string $day): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $approved = array_flip(array_map(intval(...), $this->approvalsBy($at)->whereIn('instructor_earning_id', $earningKeys)->pluck('instructor_earning_id')->all()));
        $paid = $this->tables->paymentsAreThere() ? array_flip(array_map(intval(...), $this->paidLines($at, $day)->whereIn('instructor_earning_id', $earningKeys)->pluck('instructor_earning_id')->all())) : [];
        $statuses = [];
        foreach ($earningKeys as $key) {
            $statuses[$key] = isset($paid[$key]) ? InstructorEarningStatus::Paid : (isset($approved[$key]) ? InstructorEarningStatus::Approved : InstructorEarningStatus::Waiting);
        }

        return $statuses;
    }

    /**
     * Narrow a query of lines to one status, now or as it stood at a moment.
     *
     * @param  Builder<InstructorEarning>  $query  The query.
     * @param  InstructorEarningStatus  $status  The status.
     * @param  ?\DateTimeImmutable  $at  The moment; null for now.
     * @param  ?string  $day  The day the moment falls on, `Y-m-d`; null for now.
     */
    private function ofStatus(Builder $query, InstructorEarningStatus $status, ?\DateTimeImmutable $at = null, ?string $day = null): void
    {
        $approved = $this->approvalsBy($at);
        $paymentsThere = $this->tables->paymentsAreThere();
        $id = 'instructor_earnings.id';
        match ($status) {
            InstructorEarningStatus::Waiting => $query->whereNotIn($id, $approved),
            InstructorEarningStatus::Approved => $paymentsThere ? $query->whereIn($id, $approved)->whereNotIn($id, $this->paidLines($at, $day)) : $query->whereIn($id, $approved),
            InstructorEarningStatus::Paid => $paymentsThere ? $query->whereIn($id, $this->paidLines($at, $day)) : $query->whereRaw('false'),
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
     * The row keys of the lines approved, now or by a moment, as a query to filter by.
     *
     * @param  ?\DateTimeImmutable  $at  The moment; null for now.
     * @return Builder<InstructorEarningApproval>
     */
    private function approvalsBy(?\DateTimeImmutable $at): Builder
    {
        $approvals = InstructorEarningApproval::query()->select('instructor_earning_id');
        if ($at !== null) {
            $approvals->where('created_at', '<=', self::momentText($at));
        }

        return $approvals;
    }

    /**
     * The row keys of the lines on a payment that is not voided, as a query to filter by; at a moment, a
     * payment recorded by then and paid by its day, and a void recorded by then.
     *
     * @param  ?\DateTimeImmutable  $at  The moment; null for now.
     * @param  ?string  $day  The day the moment falls on, `Y-m-d`; null for now.
     * @return Builder<InstructorPaymentLine>
     */
    private function paidLines(?\DateTimeImmutable $at = null, ?string $day = null): Builder
    {
        $voids = InstructorPaymentVoid::query()->select('instructor_payment_id');
        $lines = InstructorPaymentLine::query();
        if ($at !== null) {
            $voids->where('created_at', '<=', self::momentText($at));
            $payments = InstructorPayment::query()->where('created_at', '<=', self::momentText($at))->select('id');
            if ($day !== null) {
                $payments->where('paid_on', '<=', $day);
            }
            $lines->whereIn('instructor_payment_id', $payments);
        }

        return $lines->whereNotIn('instructor_payment_id', $voids)->select('instructor_earning_id');
    }

    /**
     * A moment as the database compares it, with its microseconds and its offset.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function momentText(\DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
