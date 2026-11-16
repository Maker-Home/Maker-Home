<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Memberships\Standing;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Enums\Recovery\RecoveryMethodRequestState;
use App\Models\Memberships\Membership;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Services\Notifications\Sequences;
use App\Services\Payments\PaymentMethods;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Requests that a person save a payment method while nothing is owed (docs/design.md PAY-49, MIG-5,
 * PAY-59, decision 35): the one writer of a request, and the one answer to whether the person has done it.
 *
 * A request starts the sequence of messages that ask, in the transaction that makes it, the same widening
 * sequence a failed payment has. Each message to a person who holds no saved method carries a link of its
 * own that saves one and never replaces one (D130, D227); a person who holds one is led to the portal's
 * payment page, where they sign in. A person asked already, for the same reason, whose request still
 * waits, is not asked again: that request answers. A request is answered once the person has a saved
 * method that was saved after it, which is read from their methods when asked, never stored, so a method
 * saved however it was saved answers it, and its later steps are silent. A person who pays for
 * memberships, every one of them canceled or ended, is never charged again, so nothing more is sent to
 * them for it and its links stop.
 */
final readonly class MethodRequests
{
    /** The most people one call asks. */
    public const int MOST_AT_ONCE = 200;

    /**
     * @param  ConnectionInterface  $database  The caller's transaction.
     * @param  Sequences  $sequences  Starts each request's sequence.
     * @param  ClockInterface  $clock  When each is made.
     * @param  PaymentMethods  $methods  Whether the person holds a saved method.
     * @param  MembershipStandings  $standings  Whether the memberships a person pays for have ended.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Sequences $sequences,
        private ClockInterface $clock,
        private PaymentMethods $methods,
        private MembershipStandings $standings,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask each person to save a method, inside the caller's transaction.
     *
     * @param  list<Person>  $people  Who is asked, each once.
     * @param  RecoveryMethodRequestReason  $reason  Why.
     * @param  ?Person  $admin  The admin who asks; null for an integration key.
     * @return list<MethodRequest> One request for each person, in their order: a new one, or the one still waiting for the same reason.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function start(array $people, RecoveryMethodRequestReason $reason, ?Person $admin): array
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A request to save a method is made inside a transaction.');
        }
        $requests = [];
        foreach ($people as $person) {
            $waiting = $this->waitingFor($person, $reason);
            if ($waiting !== null) {
                $requests[] = $waiting;

                continue;
            }
            $request = new MethodRequest(['person_id' => $person->id, 'reason' => $reason, 'requested_by_person_id' => $admin?->id, 'requested_at' => $this->clock->now()]);
            $request->save();
            $this->sequences->start(RecoveryNotices::METHOD_REQUEST, $request->publicId());
            $this->log->info('A person was asked to save a payment method', ['methodRequestId' => $request->public_id, 'reason' => $reason->value]);
            $requests[] = $request;
        }

        return $requests;
    }

    /**
     * A request by its public id; null where none has it.
     *
     * @param  string  $publicId  The request's public id.
     */
    public function find(string $publicId): ?MethodRequest
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? MethodRequest::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The person a request asks.
     *
     * @param  MethodRequest  $request  The request.
     */
    public function personOf(MethodRequest $request): Person
    {
        return Person::query()->whereKey($request->person_id)->firstOrFail();
    }

    /**
     * The person a saved method belongs to.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function personOfMethod(PaymentMethod $method): Person
    {
        return Person::query()->whereKey($method->person_id)->firstOrFail();
    }

    /**
     * When the person saved a method after the request; null while they have not, so it still waits.
     *
     * @param  MethodRequest  $request  The request.
     */
    public function savedAt(MethodRequest $request): ?CarbonImmutable
    {
        $method = PaymentMethod::query()->where('person_id', $request->person_id)->whereNotNull('saved_at')
            ->where('saved_at', '>=', $request->requested_at)->orderBy('saved_at')->first();

        return $method?->saved_at;
    }

    /**
     * Where a request stands, worked out now: saved once its person saved a method after it.
     *
     * @param  MethodRequest  $request  The request.
     */
    public function stateOf(MethodRequest $request): RecoveryMethodRequestState
    {
        return $this->savedAt($request) === null ? RecoveryMethodRequestState::Pending : RecoveryMethodRequestState::Saved;
    }

    /**
     * Whether a request still asks: it is pending, and its person does not pay only for memberships that are
     * canceled or have ended, which are never charged again. Its messages go while it does.
     *
     * @param  MethodRequest  $request  The request.
     */
    public function stillAsks(MethodRequest $request): bool
    {
        return $this->savedAt($request) === null && ! $this->paysOnlyForEnded($this->personOf($request));
    }

    /**
     * Whether a link of a request works: it still asks, and its person holds no saved method, since a link
     * saves a method and never replaces one (D130).
     *
     * @param  MethodRequest  $request  The request.
     */
    public function linkStands(MethodRequest $request): bool
    {
        return $this->stillAsks($request) && $this->methods->savedFor($this->personOf($request)) === null;
    }

    /**
     * Whether a person pays for memberships and every one of them is canceled or has ended: none of them is
     * charged again. A person who pays for none is asked for some other reason, and is not held back.
     *
     * @param  Person  $person  The person.
     */
    public function paysOnlyForEnded(Person $person): bool
    {
        $paid = array_values(Membership::query()->where('payer_person_id', $person->id)
            ->orWhereIn('household_id', Household::query()->select('id')->where('payer_person_id', $person->id))->get()->all());
        if ($paid === []) {
            return false;
        }
        $standings = $this->standings->ownStandingsAt($paid, \DateTimeImmutable::createFromInterface($this->clock->now()));
        foreach ($paid as $membership) {
            $standing = $standings[$membership->id] ?? Standing::Ended;
            if ($membership->canceled_at === null && $standing !== Standing::Ended && $standing !== Standing::Lapsed) {
                return false;
            }
        }

        return true;
    }

    /**
     * The requests, the newest first, of one state and one reason where those are given, with the person
     * each asks, for a list that keeps to the people the caller may be given before it is paged. Read in a
     * fixed number of statements, whatever the number of requests.
     *
     * @param  ?RecoveryMethodRequestState  $state  Only those of this state; all where null.
     * @param  ?RecoveryMethodRequestReason  $reason  Only those of this reason; all where null.
     * @return list<array{0: MethodRequest, 1: Person, 2: ?CarbonImmutable}> Each request, its person, and when they saved a method after it.
     */
    public function listed(?RecoveryMethodRequestState $state, ?RecoveryMethodRequestReason $reason): array
    {
        $query = MethodRequest::query()->orderByDesc('id');
        if ($reason !== null) {
            $query->where('reason', $reason->value);
        }
        $requests = array_values($query->get()->all());
        $people = Person::query()->whereIn('id', array_values(array_unique(array_map(static fn (MethodRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $saved = $this->savedAtOf($requests);
        $listed = [];
        foreach ($requests as $request) {
            $person = $people->get($request->person_id);
            $savedAt = $saved[$request->id] ?? null;
            $isSaved = $savedAt !== null;
            if (! $person instanceof Person || ($state === RecoveryMethodRequestState::Saved && ! $isSaved) || ($state === RecoveryMethodRequestState::Pending && $isSaved)) {
                continue;
            }
            $listed[] = [$request, $person, $savedAt];
        }

        return $listed;
    }

    /**
     * When the person of each request saved a method after it, read for them all in one statement.
     *
     * @param  list<MethodRequest>  $requests  The requests.
     * @return array<int, CarbonImmutable> By the requests' row keys; a request not answered is left out.
     */
    private function savedAtOf(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $methods = PaymentMethod::query()->whereIn('person_id', array_values(array_unique(array_map(static fn (MethodRequest $request): int => $request->person_id, $requests))))
            ->whereNotNull('saved_at')->orderBy('saved_at')->get(['person_id', 'saved_at']);
        $saved = [];
        foreach ($requests as $request) {
            foreach ($methods as $method) {
                if ($method->person_id === $request->person_id && $method->saved_at !== null && $method->saved_at >= $request->requested_at) {
                    $saved[$request->id] = $method->saved_at;

                    break;
                }
            }
        }

        return $saved;
    }

    /**
     * The request of a person for a reason that still waits; null for none.
     *
     * @param  Person  $person  The person.
     * @param  RecoveryMethodRequestReason  $reason  The reason.
     */
    private function waitingFor(Person $person, RecoveryMethodRequestReason $reason): ?MethodRequest
    {
        foreach (MethodRequest::query()->where('person_id', $person->id)->where('reason', $reason->value)->orderByDesc('id')->get() as $request) {
            if ($this->savedAt($request) === null) {
                return $request;
            }
        }

        return null;
    }
}
