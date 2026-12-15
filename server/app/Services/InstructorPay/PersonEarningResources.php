<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\PersonEarningStatus;
use App\Http\Resources\InstructorPay\EarningDetails;
use App\Http\Resources\InstructorPay\EarningPayment;
use App\Http\Resources\InstructorPay\PersonEarning as PersonEarningResource;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\InstructorPay\PersonEarning;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Sessions\SessionRules;

/**
 * The answer for each of some lines of what instructors earned (docs/design.md INS-4, INS-5, INS-6,
 * API-22): its person, its class by its title where it names one, the reimbursement request that wrote it, the line it corrects, the key that made it, its status,
 * the key that approved it and the payment it is on, read for a page in a fixed number of statements
 * however many lines it holds.
 */
final readonly class PersonEarningResources
{
    /**
     * @param  PersonEarningReader  $reader  The approvals, the payments and the lines corrected.
     * @param  SessionRules  $rules  What each class is called.
     * @param  IntegrationKeyService  $keys  The public id of a key that made or approved a line.
     */
    public function __construct(
        private PersonEarningReader $reader,
        private SessionRules $rules,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one line.
     *
     * @param  PersonEarning  $earning  The line.
     */
    public function one(PersonEarning $earning): PersonEarningResource
    {
        return $this->of([$earning])[0];
    }

    /**
     * The answers for some lines, in the order given.
     *
     * @param  list<PersonEarning>  $earnings  The lines.
     * @return list<PersonEarningResource>
     */
    public function of(array $earnings): array
    {
        if ($earnings === []) {
            return [];
        }
        $keys = array_map(static fn (PersonEarning $line): int => $line->id, $earnings);
        $personKeys = array_map(static fn (PersonEarning $line): int => $line->person_id, $earnings);
        $approvingKeys = $this->reader->approvingKeysOf($keys);
        $keyKeys = array_values($approvingKeys);
        foreach ($earnings as $line) {
            $keyKeys[] = $line->madeByKey();
        }
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $keyIds = $this->keys->referencesOf($keyKeys);
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (PersonEarning $line): ?int => $line->session_id, $earnings), static fn (?int $key): bool => $key !== null))))->get()->all());
        $requests = [];
        foreach (ReimbursementRequest::query()->whereIn('earning_id', $keys)->get(['public_id', 'earning_id', 'description'])->all() as $request) {
            $requests[(int) $request->earning_id] = Reference::byId($request->publicId(), $request->description);
        }
        $byKey = [];
        foreach ($sessions as $session) {
            $byKey[$session->id] = $session;
        }
        $titles = [];
        foreach ($this->rules->of($sessions) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $approved = array_flip($this->reader->approvedOf($keys));
        $payments = $this->reader->paymentsOf($keys);
        $correctedKeys = [];
        foreach ($earnings as $line) {
            if ($line->corrects_earning_id !== null) {
                $correctedKeys[] = $line->corrects_earning_id;
            }
        }
        $corrected = [];
        foreach ($this->reader->correctedOf(array_values(array_unique($correctedKeys))) as $key => $line) {
            $corrected[$key] = $line->publicId();
        }

        return array_map(static function (PersonEarning $line) use ($people, $byKey, $titles, $requests, $approved, $approvingKeys, $payments, $corrected, $keyIds): PersonEarningResource {
            $person = $people->get($line->person_id);
            if (! $person instanceof Person) {
                throw new \LogicException('An instructor of a line of earnings is never removed.');
            }
            $facts = $line->getDetails();
            $payment = $payments[$line->id] ?? null;
            $status = match (true) {
                $payment !== null => PersonEarningStatus::Paid,
                isset($approved[$line->id]) => PersonEarningStatus::Approved,
                default => PersonEarningStatus::Waiting,
            };

            return new PersonEarningResource(
                $line->publicId(),
                Reference::of($person),
                $line->session_id === null ? null : Reference::byId($byKey[$line->session_id]->publicId(), $titles[$line->session_id] ?? ''),
                $requests[$line->id] ?? null,
                $line->type,
                Money::of($line->money()),
                $line->corrects_earning_id === null ? null : $corrected[$line->corrects_earning_id] ?? null,
                $line->reason,
                self::keyIdOf($line->madeByKey(), $keyIds),
                $facts === null ? null : EarningDetails::of($facts, $line->currency),
                $status,
                self::keyIdOf($approvingKeys[$line->id] ?? null, $keyIds),
                $payment === null ? null : new EarningPayment($payment->publicId(), $payment->paid_on),
            );
        }, $earnings);
    }

    /**
     * The reference to a key that did an act; null where none did.
     *
     * @param  ?int  $keyKey  The key's row key; null where no key did it.
     * @param  array<int, Reference>  $keyIds  The reference to each key read, by row key.
     */
    private static function keyIdOf(?int $keyKey, array $keyIds): ?Reference
    {
        return $keyKey === null ? null : ($keyIds[$keyKey] ?? null);
    }
}
