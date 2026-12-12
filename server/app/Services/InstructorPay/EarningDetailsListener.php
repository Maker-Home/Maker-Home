<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\ChangedRecordsListener;
use App\Enums\Ledger\InvoiceLineType;
use App\Jobs\InstructorPay\WorkOutPersonEarnings;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\RefundLine;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Audit\AuditReader;
use App\Services\Audit\MigrationWindow;
use App\Support\Audit\ChangedRecord;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The instructor pay part's listener to changed records (docs/design.md INS-4, AUD-1): just before a
 * change commits, it finds the classes whose attendance is submitted that one of the facts their
 * instructors' figures are worked from may have moved in, and pushes one job,
 * {@see WorkOutPersonEarnings}, in that transaction, naming them. So the job exists if and only if the
 * change did, and the registrations part, the class times and the ledger are not changed for it. The facts
 * are: a payment, a refund or a credit given back of a class's seat or materials fee; a time recorded or
 * corrected; a check-in made, changed or removed, which is how an admin changes a mark or a guest count;
 * a meeting of the class added, moved or removed; and the arrangement set the one time after the
 * submission. A check-in removed is found by the registration it was made for, and a meeting removed by
 * the class it was of, as the trail keeps them. Nothing is asked while a migration runs, or while
 * the tables of what instructors earned are not there.
 */
final readonly class EarningDetailsListener implements ChangedRecordsListener
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  MigrationWindow  $migrations  Whether a migration runs now.
     * @param  AuditReader  $trail  What a check-in removed was made for.
     * @param  Dispatcher  $jobs  Pushes the job.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private MigrationWindow $migrations,
        private AuditReader $trail,
        private Dispatcher $jobs,
    ) {}

    /**
     * Push the job for the submitted classes the records may move a figure of.
     *
     * @param  non-empty-list<ChangedRecord>  $records  The records changed.
     */
    #[\Override]
    public function handleChanges(array $records): void
    {
        if ($this->migrations->isOpen() || ! $this->tables->earningsAreThere()) {
            return;
        }
        $ids = [];
        foreach ($records as $record) {
            $ids[$record->type][] = $record->publicId;
        }
        $eventKeys = [
            ...$this->byColumn(SubmittedPayArrangement::class, $ids[(new SubmittedPayArrangement)->getAuditRecordType()] ?? []),
            ...$this->byColumn(SubmittedPayShare::class, $ids[(new SubmittedPayShare)->getAuditRecordType()] ?? []),
            ...$this->ofTimeEntries($ids[(new EventTimeEntry)->getAuditRecordType()] ?? []),
            ...$this->ofCheckIns($ids[(new EventCheckIn)->getAuditRecordType()] ?? []),
            ...$this->ofMeetings($ids[(new EventMeeting)->getAuditRecordType()] ?? []),
            ...$this->ofLines([
                ...$this->lineKeys(PaymentAllocation::class, 'invoice_line_id', $ids[(new PaymentAllocation)->getAuditRecordType()] ?? []),
                ...$this->lineKeys(RefundLine::class, 'invoice_line_id', $ids[(new RefundLine)->getAuditRecordType()] ?? []),
                ...$this->lineKeys(Credit::class, 'given_back_of_line_id', $ids[(new Credit)->getAuditRecordType()] ?? []),
            ]),
        ];
        if ($eventKeys === []) {
            return;
        }
        $submitted = array_values(array_map(strval(...), Event::query()->whereKey(array_values(array_unique($eventKeys)))->whereNotNull('attendance_submitted_at')
            ->whereIn('id', SubmittedPayArrangement::query()->select('event_id'))->orderBy('id')->pluck('public_id')->all()));
        if ($submitted !== []) {
            $this->jobs->dispatch(new WorkOutPersonEarnings($submitted));
        }
    }

    /**
     * The classes of some records of what a class kept.
     *
     * @param  class-string<SubmittedPayArrangement|SubmittedPayShare>  $model  The type of record.
     * @param  list<string>  $publicIds  Their public ids.
     * @return list<int> The classes' row keys.
     */
    private function byColumn(string $model, array $publicIds): array
    {
        return $publicIds === [] ? [] : array_values(array_map(intval(...), $model::query()->whereIn('public_id', $publicIds)->pluck('event_id')->all()));
    }

    /**
     * The classes of some time entries.
     *
     * @param  list<string>  $publicIds  Their public ids.
     * @return list<int> The classes' row keys.
     */
    private function ofTimeEntries(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        return array_values(array_map(intval(...), EventMeeting::query()->whereIn('id', EventTimeEntry::query()->whereIn('public_id', $publicIds)->select('meeting_id'))->pluck('event_id')->all()));
    }

    /**
     * The classes of some check-ins, those removed by the registration the trail says each was made for.
     *
     * @param  list<string>  $publicIds  Their public ids.
     * @return list<int> The classes' row keys.
     */
    private function ofCheckIns(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $found = EventCheckIn::query()->whereIn('public_id', $publicIds)->get(['public_id', 'event_registration_id'])->all();
        $registrationKeys = array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_registration_id, $found);
        $gone = array_values(array_diff($publicIds, array_map(static fn (EventCheckIn $checkIn): string => $checkIn->public_id, $found)));
        $goneRegistrations = array_values($this->trail->referredWhenMade((new EventCheckIn)->getAuditRecordType(), 'eventRegistrationId', $gone));
        $query = Registration::query()->whereKey($registrationKeys);
        if ($goneRegistrations !== []) {
            $query->orWhereIn('public_id', $goneRegistrations);
        }

        return array_values(array_map(intval(...), $query->pluck('event_id')->all()));
    }

    /**
     * The classes of some meetings, those removed by the class the trail says each was of.
     *
     * @param  list<string>  $publicIds  Their public ids.
     * @return list<int> The classes' row keys.
     */
    private function ofMeetings(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $found = EventMeeting::query()->whereIn('public_id', $publicIds)->get(['public_id', 'event_id'])->all();
        $keys = array_map(static fn (EventMeeting $meeting): int => $meeting->event_id, $found);
        $gone = array_values(array_diff($publicIds, array_map(static fn (EventMeeting $meeting): string => $meeting->public_id, $found)));
        $goneEvents = array_values($this->trail->referredWhenMade((new EventMeeting)->getAuditRecordType(), 'eventId', $gone));
        if ($goneEvents !== []) {
            array_push($keys, ...array_values(array_map(intval(...), Event::query()->whereIn('public_id', $goneEvents)->pluck('id')->all())));
        }

        return array_values($keys);
    }

    /**
     * The lines of the ledger some rows that pay or give back a line name.
     *
     * @param  class-string<PaymentAllocation|RefundLine|Credit>  $model  The type of row.
     * @param  string  $column  The column that names the line.
     * @param  list<string>  $publicIds  Their public ids.
     * @return list<int> The lines' row keys.
     */
    private function lineKeys(string $model, string $column, array $publicIds): array
    {
        return $publicIds === [] ? [] : array_values(array_map(intval(...), $model::query()->whereIn('public_id', $publicIds)->whereNotNull($column)->pluck($column)->all()));
    }

    /**
     * The classes some lines of the ledger bill a seat or a materials fee of: by the class itself, for a
     * seat bought at it, or by a registration for it.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return list<int> The classes' row keys.
     */
    private function ofLines(array $lineKeys): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $records = array_values(array_unique(array_map(strval(...), InvoiceLine::query()->whereKey($lineKeys)
            ->whereIn('type', [InvoiceLineType::ClassSeat->value, InvoiceLineType::MaterialsFee->value])->pluck('for_record')->all())));
        if ($records === []) {
            return [];
        }

        return [
            ...array_values(array_map(intval(...), Event::query()->whereIn('public_id', $records)->pluck('id')->all())),
            ...array_values(array_map(intval(...), Registration::query()->whereIn('public_id', $records)->pluck('event_id')->all())),
        ];
    }
}
