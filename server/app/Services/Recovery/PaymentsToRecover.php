<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Queues\QueueRecordType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryMethodRequestState;
use App\Models\Recovery\MethodRequest;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Recovery\RecoverySettings;

/**
 * The items of the queue Payments to recover (docs/design.md QUE-3, PAY-26, PAY-49, R173, P6): each open
 * case of a failed payment that is with the admins, held by no hold in force, on which no personal contact
 * was logged since its day for one came; and each request to save a payment method that still asks and
 * whose day for a personal contact has come, counted from when it was asked.
 *
 * A case comes on its day for a personal contact, and leaves when a contact is logged, when it is held,
 * and when it is recovered or ends; it comes back when a hold passes its day. A request leaves when its
 * person saves a method or it no longer asks. The fact is taken to hold since the start of that day, in
 * the organization's time zone, so a take made before is not carried over. Nothing is stored to say an
 * item is in the queue.
 *
 * The cases not yet known to be over are read in batches, each in a fixed number of statements but for
 * whether what an open case is for has ended ({@see RecoveryReader::standingsOf()}).
 */
final readonly class PaymentsToRecover implements QueueReader
{
    /** How many cases are read at once. */
    private const int BATCH = 200;

    /**
     * @param  RecoveryReader  $reader  Where each case stands, its hold and its day for a contact.
     * @param  RecoveryCaseNotes  $notes  The last contact logged on each case.
     * @param  RecoveryAnnouncements  $announcements  The cases known to be over, left out.
     * @param  MethodRequests  $requests  The requests that still ask.
     * @param  MembershipDays  $days  Today, and when a day starts.
     * @param  SettingsReader  $settings  The day for a personal contact.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryCaseNotes $notes,
        private RecoveryAnnouncements $announcements,
        private MethodRequests $requests,
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * Every case and request that needs a personal contact now.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $items = [];
        $after = 0;
        do {
            $batch = $this->reader->casesAfter($after, self::BATCH, $this->announcements->casesAt(RecoveryAnnouncements::CLOSED));
            foreach ($this->caseFacts($batch) as $fact) {
                $items[] = $fact;
            }
            $after = $batch === [] ? $after : $batch[count($batch) - 1]->id;
        } while (count($batch) === self::BATCH);
        foreach ($this->requests->listed(RecoveryMethodRequestState::Pending, null) as [$request]) {
            $fact = $this->requestFact($request);
            if ($fact !== null) {
                $items[] = $fact;
            }
        }

        return $items;
    }

    /**
     * How many cases and requests need a personal contact now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * One case or request, while it needs a personal contact.
     *
     * @param  PublicId  $recordId  The case's or the request's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        $case = $this->reader->find($recordId->value);
        if ($case !== null) {
            return $this->caseFacts([$case])[0] ?? null;
        }
        $request = $this->requests->find($recordId->value);

        return $request === null || $this->requests->stateOf($request) !== RecoveryMethodRequestState::Pending ? null : $this->requestFact($request);
    }

    /**
     * The items of those of some cases that need a personal contact.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return list<QueueFact>
     */
    private function caseFacts(array $cases): array
    {
        $facts = $this->reader->factsOf($cases);
        $withAdmins = array_values(array_filter($cases, fn (RecoveryCase $case): bool => $this->reader->standingFrom($facts[$case->id]) === RecoveryCaseStanding::WithAdmins
            && $this->reader->inForce($facts[$case->id]->unreleasedHold) === null));
        if ($withAdmins === []) {
            return [];
        }
        $contacted = $this->notes->lastContactsOf(array_map(static fn (RecoveryCase $case): int => $case->id, $withAdmins));
        $payers = $this->reader->payersOf($withAdmins);
        $items = [];
        foreach ($withAdmins as $case) {
            if ($this->notes->contactOwed($case, $contacted[$case->id] ?? null)) {
                $items[] = new QueueFact(QueueRecordType::RecoveryCase, $case->publicId(), $payers[$case->id], $this->days->momentOf($this->reader->needsContactOn($case)));
            }
        }

        return $items;
    }

    /**
     * The item of a request still pending, where it still asks and its day for a personal contact has come.
     *
     * @param  MethodRequest  $request  The request.
     */
    private function requestFact(MethodRequest $request): ?QueueFact
    {
        $day = MembershipFacts::addDays($this->days->dayOf($request->requested_at), $this->settings->integer(RecoverySettings::NEEDS_CONTACT_DAY));
        if ($this->days->today() < $day || ! $this->requests->stillAsks($request)) {
            return null;
        }

        return new QueueFact(QueueRecordType::MethodRequest, $request->publicId(), $this->requests->personOf($request), $this->days->momentOf($day));
    }
}
