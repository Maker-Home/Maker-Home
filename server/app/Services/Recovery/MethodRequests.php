<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Services\Notifications\Sequences;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Requests that a person save a payment method while nothing is owed (docs/design.md PAY-49, MIG-5,
 * PAY-59, decision 35): the one writer of a request, and the one answer to whether the person has done it.
 *
 * A request starts the sequence of messages that ask, in the transaction that makes it, the same widening
 * sequence a failed payment has. Its messages lead to the portal's payment page, where the person signs
 * in, and carry no link that saves a method by itself (R178, the recommended answer to question 76). A
 * person asked already, for the same reason, whose request still waits, is not asked again: that request
 * answers. A request is answered once the person has a saved method that was saved after it, which is
 * read from their methods when asked, never stored, so a method saved however it was saved answers it,
 * and its later steps are silent.
 */
final readonly class MethodRequests
{
    /** The most people one call asks. */
    public const int MOST_AT_ONCE = 200;

    /**
     * @param  ConnectionInterface  $database  The caller's transaction.
     * @param  Sequences  $sequences  Starts each request's sequence.
     * @param  ClockInterface  $clock  When each is made.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Sequences $sequences,
        private ClockInterface $clock,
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
     * Every request, the newest first, with the person each asks, for a list that keeps to the people the
     * caller may be given before it is paged.
     *
     * @return list<MethodRequest>
     */
    public function all(): array
    {
        return array_values(MethodRequest::query()->orderByDesc('id')->get()->all());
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
