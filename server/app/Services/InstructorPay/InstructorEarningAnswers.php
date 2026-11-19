<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Http\Resources\InstructorPay\EarningClass;
use App\Http\Resources\InstructorPay\EarningFacts;
use App\Http\Resources\InstructorPay\EarningInstructor;
use App\Http\Resources\InstructorPay\EarningPayment;
use App\Http\Resources\InstructorPay\EarningQuestion;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningQuestion;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\PublicId;

/**
 * The answer for each of some lines of what instructors earned (docs/design.md INS-4, INS-5, INS-6,
 * INS-7, API-22): its instructor, its class by its title, the line it corrects, the key that made it, its
 * status, the key that approved it, the payment it is on and its latest question with who answered it, read for a page in a fixed number of statements however
 * many lines it holds.
 */
final readonly class InstructorEarningAnswers
{
    /**
     * @param  InstructorEarningReader  $reader  The approvals, the payments and the lines corrected.
     * @param  EventRules  $rules  What each class is called.
     * @param  IntegrationKeyService  $keys  The public id of a key that made or approved a line, or answered a question.
     */
    public function __construct(
        private InstructorEarningReader $reader,
        private EventRules $rules,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one line.
     *
     * @param  InstructorEarning  $earning  The line.
     */
    public function one(InstructorEarning $earning): Answer
    {
        return $this->of([$earning])[0];
    }

    /**
     * The answers for some lines, in the order given.
     *
     * @param  list<InstructorEarning>  $earnings  The lines.
     * @return list<Answer>
     */
    public function of(array $earnings): array
    {
        if ($earnings === []) {
            return [];
        }
        $keys = array_map(static fn (InstructorEarning $line): int => $line->id, $earnings);
        $questions = $this->reader->latestQuestionsOf($keys);
        $personKeys = array_map(static fn (InstructorEarning $line): int => $line->person_id, $earnings);
        $approvingKeys = $this->reader->approvingKeysOf($keys);
        $keyKeys = array_values($approvingKeys);
        foreach ($earnings as $line) {
            $keyKeys[] = $line->madeByKey();
        }
        foreach ($questions as $question) {
            if ($question->answered_by_person_id !== null) {
                $personKeys[] = $question->answered_by_person_id;
            }
            $keyKeys[] = $question->answered_by_integration_key_id;
        }
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $keyIds = $this->keys->publicIdsOf($keyKeys);
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorEarning $line): int => $line->event_id, $earnings))))->get()->all());
        $byKey = [];
        foreach ($events as $event) {
            $byKey[$event->id] = $event;
        }
        $titles = [];
        foreach ($this->rules->of($events) as $key => $set) {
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

        return array_map(static function (InstructorEarning $line) use ($people, $byKey, $titles, $approved, $approvingKeys, $payments, $corrected, $questions, $keyIds): Answer {
            $person = $people->get($line->person_id);
            if (! $person instanceof Person) {
                throw new \LogicException('An instructor of a line of earnings is never removed.');
            }
            $facts = $line->facts();
            $payment = $payments[$line->id] ?? null;
            $status = match (true) {
                $payment !== null => InstructorEarningStatus::Paid,
                isset($approved[$line->id]) => InstructorEarningStatus::Approved,
                default => InstructorEarningStatus::Waiting,
            };

            return new Answer(
                $line->publicId(),
                EarningInstructor::of($person),
                new EarningClass($byKey[$line->event_id]->publicId(), $titles[$line->event_id] ?? ''),
                $line->type,
                Money::of($line->money()),
                $line->corrects_earning_id === null ? null : $corrected[$line->corrects_earning_id] ?? null,
                $line->reason,
                self::keyIdOf($line->madeByKey(), $keyIds),
                $facts === null ? null : EarningFacts::of($facts, $line->currency),
                $status,
                self::keyIdOf($approvingKeys[$line->id] ?? null, $keyIds),
                $payment === null ? null : new EarningPayment($payment->publicId(), $payment->paid_on),
                self::questionOf($questions[$line->id] ?? null, $people->all(), $keyIds),
            );
        }, $earnings);
    }

    /**
     * The public id of a key that did an act; null where none did.
     *
     * @param  ?int  $keyKey  The key's row key; null where no key did it.
     * @param  array<int, PublicId>  $keyIds  The public id of each key read, by row key.
     */
    private static function keyIdOf(?int $keyKey, array $keyIds): ?PublicId
    {
        return $keyKey === null ? null : ($keyIds[$keyKey] ?? null);
    }

    /**
     * The answer of a line's latest question; null for none.
     *
     * @param  ?InstructorEarningQuestion  $question  The question.
     * @param  array<int, Person>  $people  The people read, by row key, who answered among them.
     * @param  array<int, PublicId>  $keyIds  The public id of each key that answered, by row key.
     */
    private static function questionOf(?InstructorEarningQuestion $question, array $people, array $keyIds): ?EarningQuestion
    {
        if ($question === null) {
            return null;
        }
        $answeredBy = $question->answered_by_person_id === null ? null : ($people[$question->answered_by_person_id] ?? null);

        return new EarningQuestion(
            $question->note,
            $question->created_at,
            $question->answer,
            $question->answered_at,
            $answeredBy === null ? null : PersonSummary::of($answeredBy),
            $question->answered_by_integration_key_id === null ? null : ($keyIds[$question->answered_by_integration_key_id] ?? null),
        );
    }
}
