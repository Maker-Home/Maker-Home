<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The tasks of the list Payments to recover (docs/design.md QUE-3, PAY-26, R173, P6): each open case of a
 * failed payment that is with the admins, held by no hold in force, on which no personal contact was
 * logged since its day for one came.
 *
 * A case comes on its day for a personal contact, and leaves when a contact is logged, when it is held,
 * and when it is recovered or ends; it comes back when a hold passes its day. The fact is taken to hold since the start of that day, in
 * the organization's time zone, so a take made before is not carried over. Nothing is stored to say an
 * item is in the task list.
 *
 * The cases not yet known to be over are read in batches, each in a fixed number of statements but for
 * whether what an open case is for has ended ({@see RecoveryReader::standingsOf()}).
 */
final readonly class PaymentsToRecover implements TaskListReader
{
    /** How many cases are read at once. */
    private const int BATCH = 200;

    /**
     * @param  RecoveryReader  $reader  Where each case stands, its hold and its day for a contact.
     * @param  RecoveryCaseNotes  $notes  The last contact logged on each case.
     * @param  RecoveryAnnouncements  $announcements  The cases known to be over, left out.
     * @param  MembershipDays  $days  When a day starts.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryCaseNotes $notes,
        private RecoveryAnnouncements $announcements,
        private MembershipDays $days,
    ) {}

    /**
     * Every case that needs a personal contact now.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $items = [];
        $after = 0;
        do {
            $batch = $this->reader->casesAfter($after, self::BATCH, $this->announcements->casesAt(RecoveryAnnouncements::CLOSED));
            foreach ($this->getCaseDetails($batch) as $detail) {
                $items[] = $detail;
            }
            $after = $batch === [] ? $after : $batch[count($batch) - 1]->id;
        } while (count($batch) === self::BATCH);

        return $items;
    }

    /**
     * How many cases need a personal contact now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One case, while it needs a personal contact.
     *
     * @param  PublicId  $recordId  The case's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $case = $this->reader->find($recordId->value);

        return $case === null ? null : $this->getCaseDetails([$case])[0] ?? null;
    }

    /**
     * The items of those of some cases that need a personal contact.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return list<TaskDetails>
     */
    private function getCaseDetails(array $cases): array
    {
        $details = $this->reader->getDetails($cases);
        $withAdmins = array_values(array_filter($cases, fn (RecoveryCase $case): bool => $this->reader->standingFrom($details[$case->id]) === RecoveryCaseStanding::WithAdmins
            && $this->reader->inForce($details[$case->id]->unreleasedHold) === null));
        if ($withAdmins === []) {
            return [];
        }
        $contacted = $this->notes->lastContactsOf(array_map(static fn (RecoveryCase $case): int => $case->id, $withAdmins));
        $payers = $this->reader->payersOf($withAdmins);
        $items = [];
        foreach ($withAdmins as $case) {
            if ($this->notes->contactOwed($case, $contacted[$case->id] ?? null)) {
                $items[] = new TaskDetails(TaskRecordType::RecoveryCase, $case->publicId(), $payers[$case->id], $this->days->momentOf($this->reader->needsContactOn($case)));
            }
        }

        return $items;
    }
}
