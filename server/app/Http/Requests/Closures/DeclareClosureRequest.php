<?php

declare(strict_types=1);

namespace App\Http\Requests\Closures;

use App\Enums\Closures\ClosureEventAction;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Closures\ClosureEventChoice;
use App\Support\Closures\NewClosure;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of declaring a closure (docs/design.md EVT-27): its period, why, the board's announcement, and
 * for each event of the period the board names, whether it is canceled or its instructors are asked.
 */
#[Describes('When the closure starts.', field: 'startsAt')]
#[Describes('When it ends: after its start, in the future, and at most 366 days after its start. A period that began before now and ends later is taken.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes('Why, as everyone registered for an event it cancels reads it.', field: 'reason')]
#[Describes('The board\'s announcement, in plain text, which every member in good standing or in grace is sent.', field: 'announcement')]
#[Describes('The events of the period the board names, each once. An event of the period that is not named is kept as it is.', field: 'events', checkedBeyondRules: true)]
#[Describes('A published event, not canceled, with a meeting in the period; any other is refused with unknownReference.', field: 'events.*.eventId')]
#[Describes('Cancel it, as an admin\'s cancel does, or ask its instructors to decide, which needs an instructor on record.', field: 'events.*.action')]
#[Example(['startsAt' => '2030-09-10T00:00:00Z', 'endsAt' => '2030-09-12T00:00:00Z', 'reason' => 'A storm is coming.', 'announcement' => 'The space is closed while the storm passes. Stay safe.', 'events' => [['eventId' => 'Ev4tLb9WpY8sHdKq7mZx2N', 'action' => 'cancel']]])]
final class DeclareClosureRequest extends ApiRequest
{
    /** The most characters of a reason. */
    public const int REASON_MAX = 500;

    /** The most characters of an announcement: the longest body of a notice an admin words. */
    public const int ANNOUNCEMENT_MAX = 20000;

    /** The most events one closure names. */
    public const int MOST_EVENTS = 200;

    /** The most days a closure lasts. */
    public const int MOST_DAYS = 366;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'startsAt' => ['required', 'string', EventFields::MOMENT_FORMATS],
            'endsAt' => ['required', 'string', EventFields::MOMENT_FORMATS],
            'reason' => ['required', 'string', 'min:1', 'max:'.self::REASON_MAX, MailingListFields::LINE_PATTERN],
            'announcement' => ['required', 'string', 'min:1', 'max:'.self::ANNOUNCEMENT_MAX, MailingListFields::TEXT_PATTERN],
            'events' => ['present', 'list', 'max:'.self::MOST_EVENTS],
            'events.*' => ['array'],
            'events.*.eventId' => ['required', 'string', EventFields::ID_PATTERN],
            'events.*.action' => ['required', Rule::enum(ClosureEventAction::class)],
        ];
    }

    /**
     * The checks the rules cannot state: the period ends after it starts, ends in the future and lasts at
     * most 366 days, and each event is named once.
     *
     * @param  ClockInterface  $clock  The time now.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(ClockInterface $clock): array
    {
        return ['events' => function (Validator $validator): void {
            $events = $this->input('events');
            $seen = [];
            foreach (is_array($events) ? $events : [] as $index => $event) {
                $eventId = is_array($event) ? ($event['eventId'] ?? null) : null;
                if (! is_string($eventId)) {
                    continue;
                }
                if (isset($seen[$eventId])) {
                    $validator->errors()->add("events.{$index}.eventId", 'Each event is named once.');
                }
                $seen[$eventId] = true;
            }
        }, 'endsAt' => function (Validator $validator) use ($clock): void {
            $startsAt = $this->input('startsAt');
            $endsAt = $this->input('endsAt');
            if ($validator->errors()->has('startsAt') || $validator->errors()->has('endsAt') || ! is_string($startsAt) || ! is_string($endsAt)) {
                return;
            }
            $start = CarbonImmutable::parse($startsAt);
            $end = CarbonImmutable::parse($endsAt);
            if ($end->lessThanOrEqualTo($start)) {
                $validator->errors()->add('endsAt', 'The end time must be after the start time.');
            } elseif ($end->lessThanOrEqualTo($clock->now())) {
                $validator->errors()->add('endsAt', 'The end time must be in the future.');
            } elseif ($end->greaterThan($start->addDays(self::MOST_DAYS))) {
                $validator->errors()->add('endsAt', 'A closure lasts at most '.self::MOST_DAYS.' days.');
            }
        }];
    }

    /**
     * The closure, as sent.
     */
    public function closure(): NewClosure
    {
        $events = [];
        $sent = $this->validated('events');
        foreach (is_array($sent) ? $sent : [] as $event) {
            if (is_array($event)) {
                $events[] = new ClosureEventChoice((string) $event['eventId'], ClosureEventAction::from((string) $event['action']));
            }
        }

        return new NewClosure(
            CarbonImmutable::parse((string) $this->validated('startsAt'))->utc()->toDateTimeImmutable(),
            CarbonImmutable::parse((string) $this->validated('endsAt'))->utc()->toDateTimeImmutable(),
            (string) $this->validated('reason'),
            (string) $this->validated('announcement'),
            $events,
        );
    }
}
