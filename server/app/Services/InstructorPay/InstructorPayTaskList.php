<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\InstructorPay\PersonEarningStatus;
use App\Enums\InstructorPay\PersonEarningType;
use App\Enums\Tasks\TaskRecordType;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonEarningApproval;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRules;
use App\Support\PublicId;
use App\Support\Tasks\PersonEarningDetails;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The treasurer's task list of instructor pay (docs/design.md INS-5, INS-6, QUE-2, QUE-3): each line of
 * earnings that waits for approval, since it was added; and each approved line on no payment that stands
 * whose amount is not nothing, since it was approved. A reimbursement line is the list Reimbursements' and not
 * this one's (PAY-76). A line is one item, about its instructor, with its class, its amount and its status. A
 * line leaves by itself when it is approved, where it is of nothing, and when it is paid. Nothing is stored to
 * say anything is in the task list. Its items are read in a fixed number of statements and its count in one.
 */
final readonly class InstructorPayTaskList implements TaskListReader
{
    /**
     * @param  PersonEarningReader  $reader  The lines that wait and the lines owed.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  SessionRules  $rules  What each class is called.
     */
    public function __construct(
        private PersonEarningReader $reader,
        private PayArrangementTables $tables,
        private SessionRules $rules,
    ) {}

    /**
     * Every line of pay that waits or is owed, the oldest first.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        if (! $this->tables->earningsAreThere()) {
            return [];
        }
        $details = $this->getDetails(array_values($this->ofPay()->get()->all()));
        usort($details, static fn (TaskDetails $one, TaskDetails $other): int => $one->since <=> $other->since);

        return $details;
    }

    /**
     * How many lines of pay wait or are owed.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->earningsAreThere() ? $this->ofPay()->reorder()->count() : 0;
    }

    /**
     * One line of pay, while it waits or is owed.
     *
     * @param  PublicId  $recordId  The line's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }
        $line = $this->ofPay()->where('public_id', $recordId->value)->first();

        return $line instanceof PersonEarning ? ($this->getDetails([$line])[0] ?? null) : null;
    }

    /**
     * The lines that wait or are owed, but reimbursement lines, which the list Reimbursements holds.
     *
     * @return Builder<PersonEarning>
     */
    private function ofPay(): Builder
    {
        return $this->reader->waitingOrOwed()->where('type', '<>', PersonEarningType::Reimbursement->value);
    }

    /**
     * The items of some lines, each about its instructor, with its class, its amount and its status.
     *
     * @param  list<PersonEarning>  $lines  The lines, each waiting or owed.
     * @return list<TaskDetails>
     */
    private function getDetails(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (PersonEarning $line): int => $line->person_id, $lines))))->get()->keyBy('id');
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (PersonEarning $line): ?int => $line->session_id, $lines), static fn (?int $key): bool => $key !== null))))->get()->all());
        $sessionIds = [];
        foreach ($sessions as $session) {
            $sessionIds[$session->id] = $session->publicId();
        }
        $titles = [];
        foreach ($this->rules->of($sessions) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $keys = array_map(static fn (PersonEarning $line): int => $line->id, $lines);
        $approvedAt = [];
        foreach (PersonEarningApproval::query()->whereIn('person_earning_id', $keys)->get()->all() as $approval) {
            $approvedAt[$approval->person_earning_id] = $approval->created_at;
        }
        $details = [];
        foreach ($lines as $line) {
            $person = $people->get($line->person_id);
            if (! $person instanceof Person || $line->session_id === null || ! isset($sessionIds[$line->session_id])) {
                continue;
            }
            // Since what holds it: its adding while it waits, its approval while it is owed.
            $approved = $approvedAt[$line->id] ?? null;
            $status = $approved === null ? PersonEarningStatus::Waiting : PersonEarningStatus::Approved;
            $since = $approved ?? $line->created_at;
            $details[] = new TaskDetails(
                TaskRecordType::PersonEarning,
                $line->publicId(),
                $person,
                $since,
                personEarning: new PersonEarningDetails($sessionIds[$line->session_id], $titles[$line->session_id] ?? '', $line->money(), $status),
            );
        }

        return $details;
    }
}
