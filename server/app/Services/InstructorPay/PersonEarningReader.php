<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\PersonEarningState;
use App\Enums\InstructorPay\PersonEarningType;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonEarningApproval;
use App\Models\InstructorPay\PersonPayment;
use App\Models\InstructorPay\PersonPaymentLine;
use App\Models\InstructorPay\PersonPaymentVoid;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads what instructors earned (INS-4, INS-5, INS-6, P6): one line by its id, a page of
 * lines, the lines that wait for approval and the lines owed. An earning's status is worked out from its
 * approval and its payments each time: waiting while it has no approval, approved once it has one, and
 * paid while it is on a payment that is not voided. While the migration that adds the tables is pending,
 * there are none; while the one that adds the payments is pending, none is paid.
 */
final readonly class PersonEarningReader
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
    public function find(string $publicId): ?PersonEarning
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }

        return PersonEarning::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of lines, the oldest first.
     *
     * @param  ?string  $personId  The instructor's public id; null for every one.
     * @param  ?string  $sessionId  The session's public id; null for every one.
     * @param  ?PersonEarningState  $status  Their status; null for every one.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PersonEarning>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $sessionId, ?PersonEarningState $status, PageRequest $page): Page|Refusal
    {
        if (! $this->tables->earningsAreThere()) {
            return Page::empty($page);
        }
        $query = PersonEarning::query()->orderBy('person_earnings.id');
        if ($personId !== null) {
            $query->whereIn('person_earnings.person_id', Person::query()->where('public_id', $personId)->select('id'));
        }
        if ($sessionId !== null) {
            $query->whereIn('person_earnings.session_id', Session::query()->where('public_id', $sessionId)->select('id'));
        }
        if ($status !== null) {
            $this->ofStatus($query, $status);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<PersonEarning>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * Whether any line of what an instructor is owed is on file, of any type and amount: a line keeps the
     * currency it was made in, so the organization's currency is fixed from then on. One statement.
     */
    public function holdsAnyLine(): bool
    {
        return PersonEarning::query()->exists();
    }

    /**
     * The lines that wait for approval, the oldest first.
     *
     * @return Builder<PersonEarning>
     */
    public function waiting(): Builder
    {
        return PersonEarning::query()->whereNotIn('id', PersonEarningApproval::query()->select('person_earning_id'))->orderBy('id');
    }

    /**
     * The approved lines on no payment that stands whose amount is not nothing, the oldest first: what is
     * owed to instructors and not paid yet. A line of nothing is never owed, and one below nothing, a
     * correction after a payment, is owed back and netted against the others. A reimbursement line that is
     * voided, and the line that voids it, net to nothing and are owed by neither (PAY-77).
     *
     * @return Builder<PersonEarning>
     */
    public function owed(): Builder
    {
        $query = PersonEarning::query()->whereIn('id', PersonEarningApproval::query()->select('person_earning_id'))->where('amount', '<>', 0)->whereNotIn('id', $this->voidedReimbursements())->orderBy('id');
        if ($this->tables->paymentsAreThere()) {
            $query->whereNotIn('id', $this->paidLines());
        }

        return $query;
    }

    /**
     * The lines that wait for approval and the lines owed, each once, the oldest first: the list of
     * instructor pay.
     *
     * @return Builder<PersonEarning>
     */
    public function waitingOrOwed(): Builder
    {
        $paid = $this->tables->paymentsAreThere() ? $this->paidLines() : null;

        return PersonEarning::query()->where(function (Builder $either) use ($paid): void {
            $approved = PersonEarningApproval::query()->select('person_earning_id');
            $voided = $this->voidedReimbursements();
            $either->whereNotIn('id', $approved)->orWhere(static function (Builder $owed) use ($paid, $voided): void {
                $owed->where('amount', '<>', 0)->whereNotIn('id', $voided);
                if ($paid !== null) {
                    $owed->whereNotIn('id', $paid);
                }
            });
        })->orderBy('id');
    }

    /**
     * The row keys of the reimbursement lines that are voided and of the lines that void them, as a query to
     * filter by (PAY-77): each pair nets to nothing.
     *
     * @return Builder<PersonEarning>
     */
    public function voidedReimbursements(): Builder
    {
        $voids = PersonEarning::query()->where('type', PersonEarningType::Reimbursement->value)->whereNotNull('corrects_earning_id');

        return PersonEarning::query()->where('type', PersonEarningType::Reimbursement->value)->where(static function (Builder $pair) use ($voids): void {
            $pair->whereNotNull('corrects_earning_id')->orWhereIn('id', (clone $voids)->select('corrects_earning_id'));
        })->select('id');
    }

    /**
     * The payment that stands of each of some lines that are paid, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, PersonPayment> By the line's row key; a line on none is left out.
     */
    public function paymentsOf(array $earningKeys): array
    {
        if ($earningKeys === [] || ! $this->tables->paymentsAreThere()) {
            return [];
        }
        $payments = [];
        $rows = PersonPayment::query()
            ->join('person_payment_lines', 'person_payment_lines.person_payment_id', '=', 'person_payments.id')
            ->whereIn('person_payment_lines.person_earning_id', $earningKeys)
            ->whereNotIn('person_payments.id', PersonPaymentVoid::query()->select('person_payment_id'))
            ->select(['person_payments.*', 'person_payment_lines.person_earning_id as paid_earning_id'])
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

        return array_values(array_map(intval(...), PersonEarningApproval::query()->whereIn('person_earning_id', $earningKeys)->pluck('person_earning_id')->all()));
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
        if ($earningKeys === [] || ! $this->keyColumns->isThere('person_earning_approvals.approved_by_integration_key_id')) {
            return [];
        }
        $keys = [];
        foreach (PersonEarningApproval::query()->whereIn('person_earning_id', $earningKeys)->whereNotNull('approved_by_integration_key_id')->get(['person_earning_id', 'approved_by_integration_key_id'])->all() as $approval) {
            $keys[$approval->person_earning_id] = (int) $approval->approved_by_integration_key_id;
        }

        return $keys;
    }

    /**
     * Some lines by their row keys, in one statement.
     *
     * @param  list<int>  $earningKeys  The lines' row keys.
     * @return array<int, PersonEarning> By row key.
     */
    public function correctedOf(array $earningKeys): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $lines = [];
        foreach (PersonEarning::query()->whereKey($earningKeys)->get()->all() as $line) {
            $lines[$line->id] = $line;
        }

        return $lines;
    }

    /**
     * The lines on file at a moment of one status as it stood then, the oldest first (REP-2): a line
     * counts from when it was made, an approval from when it was given, and a payment from the day it was
     * paid and only once it was recorded, until a void recorded by then.
     *
     * @param  PersonEarningState  $status  The status.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  string  $day  The day the moment falls on, `Y-m-d`, in the organization's time zone.
     * @return Builder<PersonEarning>
     */
    public function ofStatusAt(PersonEarningState $status, \DateTimeImmutable $at, string $day): Builder
    {
        $query = PersonEarning::query()->where('created_at', '<=', self::momentText($at))->orderBy('id');
        $this->ofStatus($query, $status, $at, $day);

        return $query;
    }

    /**
     * The status of each of some lines at a moment, as {@see ofStatusAt()} reads it, in two statements.
     *
     * @param  list<int>  $earningKeys  The lines' row keys, each on file by then.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  string  $day  The day the moment falls on, `Y-m-d`.
     * @return array<int, PersonEarningState> By the lines' row keys, every one given.
     */
    public function statusesAt(array $earningKeys, \DateTimeImmutable $at, string $day): array
    {
        if ($earningKeys === []) {
            return [];
        }
        $approved = array_flip(array_map(intval(...), $this->approvalsBy($at)->whereIn('person_earning_id', $earningKeys)->pluck('person_earning_id')->all()));
        $paid = $this->tables->paymentsAreThere() ? array_flip(array_map(intval(...), $this->paidLines($at, $day)->whereIn('person_earning_id', $earningKeys)->pluck('person_earning_id')->all())) : [];
        $statuses = [];
        foreach ($earningKeys as $key) {
            $statuses[$key] = isset($paid[$key]) ? PersonEarningState::Paid : (isset($approved[$key]) ? PersonEarningState::Approved : PersonEarningState::Waiting);
        }

        return $statuses;
    }

    /**
     * Narrow a query of lines to one status, now or as it stood at a moment.
     *
     * @param  Builder<PersonEarning>  $query  The query.
     * @param  PersonEarningState  $status  The status.
     * @param  ?\DateTimeImmutable  $at  The moment; null for now.
     * @param  ?string  $day  The day the moment falls on, `Y-m-d`; null for now.
     */
    private function ofStatus(Builder $query, PersonEarningState $status, ?\DateTimeImmutable $at = null, ?string $day = null): void
    {
        $approved = $this->approvalsBy($at);
        $paymentsThere = $this->tables->paymentsAreThere();
        $id = 'person_earnings.id';
        match ($status) {
            PersonEarningState::Waiting => $query->whereNotIn($id, $approved),
            PersonEarningState::Approved => $paymentsThere ? $query->whereIn($id, $approved)->whereNotIn($id, $this->paidLines($at, $day)) : $query->whereIn($id, $approved),
            PersonEarningState::Paid => $paymentsThere ? $query->whereIn($id, $this->paidLines($at, $day)) : $query->whereRaw('false'),
        };
    }

    /**
     * The row keys of the lines approved, now or by a moment, as a query to filter by.
     *
     * @param  ?\DateTimeImmutable  $at  The moment; null for now.
     * @return Builder<PersonEarningApproval>
     */
    private function approvalsBy(?\DateTimeImmutable $at): Builder
    {
        $approvals = PersonEarningApproval::query()->select('person_earning_id');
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
     * @return Builder<PersonPaymentLine>
     */
    private function paidLines(?\DateTimeImmutable $at = null, ?string $day = null): Builder
    {
        $voids = PersonPaymentVoid::query()->select('person_payment_id');
        $lines = PersonPaymentLine::query();
        if ($at !== null) {
            $voids->where('created_at', '<=', self::momentText($at));
            $payments = PersonPayment::query()->where('created_at', '<=', self::momentText($at))->select('id');
            if ($day !== null) {
                $payments->where('paid_on', '<=', $day);
            }
            $lines->whereIn('person_payment_id', $payments);
        }

        return $lines->whereNotIn('person_payment_id', $voids)->select('person_earning_id');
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
