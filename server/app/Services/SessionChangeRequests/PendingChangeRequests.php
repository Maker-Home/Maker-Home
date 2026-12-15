<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Withdraws the request waiting on a class that is moved or canceled by anyone (docs/design.md EVT-11): the
 * events part asks it in the transaction that makes the move or the cancel ({@see SessionRepository}), with the
 * class locked, so the request is withdrawn with the change and never outlives it. It withdraws too the
 * request of a person taken off the class ({@see SessionInstructors::set()}), in the transaction that takes
 * them off, so a request never outlives its asker's right. Nothing is sent for it,
 * and nobody is named as having decided it. An approval marks its own request approved before the change
 * is made, so it is not withdrawn here.
 */
final readonly class PendingChangeRequests
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the change runs in. Its default connection is asked at each call.
     * @param  SessionDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionDays $days,
    ) {}

    /**
     * Withdraw the request of a class that waits, where there is one.
     *
     * @param  Session  $session  The class, locked by the change.
     * @return int How many were withdrawn: one or none.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function withdrawOf(Session $session): int
    {
        return $this->withdraw($session, null);
    }

    /**
     * Withdraw the request of a class that waits, where one of some people asked it: those taken off the
     * class, whose right to the request ends with their right over the class.
     *
     * @param  Session  $session  The class, locked by the change.
     * @param  list<int>  $personKeys  The row keys of the people taken off.
     * @return int How many were withdrawn: one or none.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function withdrawAskedBy(Session $session, array $personKeys): int
    {
        return $personKeys === [] ? 0 : $this->withdraw($session, $personKeys);
    }

    /**
     * Withdraw the request of a class that waits, of anyone or of some people alone.
     *
     * @param  Session  $session  The class, locked by the change.
     * @param  ?list<int>  $personKeys  The row keys of the people whose request is withdrawn; null for anyone's.
     * @return int How many were withdrawn: one or none.
     *
     * @throws \LogicException When no transaction is open.
     */
    private function withdraw(Session $session, ?array $personKeys): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A waiting request is withdrawn inside the change that makes it moot.');
        }
        $withdrawn = 0;
        $query = SessionChangeRequest::query()->where('session_id', $session->id)->where('state', SessionChangeRequestState::Pending->value);
        if ($personKeys !== null) {
            $query->whereIn('requested_by_person_id', $personKeys);
        }
        foreach ($query->lockForUpdate()->get() as $request) {
            $request->state = SessionChangeRequestState::Withdrawn;
            $request->decided_at = CarbonImmutable::instance($this->days->now());
            $request->save();
            $withdrawn++;
        }

        return $withdrawn;
    }
}
