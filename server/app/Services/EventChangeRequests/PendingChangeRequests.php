<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Withdraws the request waiting on a class that is moved or canceled by anyone (docs/design.md EVT-11): the
 * events part asks it in the transaction that makes the move or the cancel ({@see EventBook}), with the
 * class locked, so the request is withdrawn with the change and never outlives it. Nothing is sent for it,
 * and nobody is named as having decided it. An approval marks its own request approved before the change
 * is made, so it is not withdrawn here.
 */
final readonly class PendingChangeRequests
{
    /**
     * @param  ConnectionInterface  $database  The transaction the change runs in.
     * @param  EventDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventDays $days,
    ) {}

    /**
     * Withdraw the request of a class that waits, where there is one.
     *
     * @param  Event  $event  The class, locked by the change.
     * @return int How many were withdrawn: one or none.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function withdrawOf(Event $event): int
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A waiting request is withdrawn inside the change that makes it moot.');
        }
        $withdrawn = 0;
        foreach (EventChangeRequest::query()->where('event_id', $event->id)->where('state', EventChangeRequestState::Pending->value)->lockForUpdate()->get() as $request) {
            $request->state = EventChangeRequestState::Withdrawn;
            $request->decided_at = CarbonImmutable::instance($this->days->now());
            $request->save();
            $withdrawn++;
        }

        return $withdrawn;
    }
}
