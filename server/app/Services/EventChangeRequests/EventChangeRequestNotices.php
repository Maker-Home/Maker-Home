<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Notifications\Notifier;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use Carbon\CarbonImmutable;

/**
 * The two notices of a request to move or cancel a class (docs/design.md EVT-11, MSG-2, NTF-5): the
 * instructor who asked is told when an admin approves it, that it is done, and when an admin declines it,
 * with the admin's words. Each names the class and what was asked, goes by the person's choice of channels,
 * cannot be turned off, and goes only while the request still stands as it says. Neither carries a link or
 * a secret.
 */
final readonly class EventChangeRequestNotices
{
    /** An admin approved the request, and the change is made. */
    public const string APPROVED = 'eventChangeRequest.approved';

    /** An admin declined the request. */
    public const string DECLINED = 'eventChangeRequest.declined';

    /** Each notice, with the state the request must be in for it to go. */
    private const array STATES = [self::APPROVED => EventChangeRequestState::Approved, self::DECLINED => EventChangeRequestState::Declined];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'class' => 'Sample class',
        'asked' => 'move it to Saturday 4 May at 6:00 pm, in Sample area',
        'reason' => 'That area is booked that evening.',
    ];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  EventRules  $rules  The class's title.
     * @param  AreaRepository  $areas  The area a move asks.
     * @param  EventDays  $days  The organization's time of a moment.
     */
    public function __construct(
        private Notifier $notifier,
        private EventRules $rules,
        private AreaRepository $areas,
        private EventDays $days,
    ) {}

    /**
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::toInstructor(self::APPROVED, 'Your request for {class} was approved', 'You asked to {asked}. An admin approved it, and it is done.'),
            self::toInstructor(self::DECLINED, 'Your request for {class} was declined', 'You asked to {asked}. An admin declined it: {reason}'),
        ];
    }

    /**
     * Send one notice to the instructor who asked, where the request still stands as the notice says.
     *
     * @param  string  $key  {@see APPROVED} or {@see DECLINED}.
     * @param  string  $requestId  The request's public id.
     * @return bool Whether it was handed to the notifier: false for a request gone, or no longer decided so.
     *
     * @throws \LogicException For a key that is not one of the two.
     */
    public function send(string $key, string $requestId): bool
    {
        $state = self::STATES[$key] ?? throw new \LogicException("A request to change a class sends no notice {$key}.");
        $request = EventChangeRequest::query()->where('public_id', $requestId)->first();
        if ($request === null || $request->state !== $state || $request->decided_at === null) {
            return false;
        }
        $person = Person::query()->whereKey($request->requested_by_person_id)->first();
        $event = Event::query()->whereKey($request->event_id)->first();
        if ($person === null || $event === null) {
            return false;
        }
        $parameters = ['class' => $this->rules->one($event)->title, 'asked' => $this->asked($request)];
        if ($key === self::DECLINED) {
            $parameters['reason'] = (string) $request->decline_reason;
        }
        $this->notifier->send($key, new NotificationTarget(Recipient::person($person), $parameters), $key.'.'.$request->public_id);

        return true;
    }

    /**
     * What a request asked, as a notice says it after "You asked to".
     *
     * @param  EventChangeRequest  $request  The request.
     */
    private function asked(EventChangeRequest $request): string
    {
        if ($request->type === EventChangeRequestType::Cancel) {
            return 'cancel it';
        }
        $parts = [];
        $first = $request->meetings === null || $request->meetings === [] ? null : min(array_map(static fn (array $meeting): string => $meeting['startsAt'], $request->meetings));
        if ($first !== null) {
            $parts[] = 'to '.$this->days->local(CarbonImmutable::parse($first))->format('l j F \a\t g:i a');
        }
        // The place as the calendar gives it: the first area of the first meeting asked.
        $meetings = $request->meetings ?? [];
        usort($meetings, static fn (array $one, array $other): int => strcmp($one['startsAt'], $other['startsAt']));
        $areaId = $meetings[0]['areas'][0]['areaId'] ?? null;
        $area = $areaId === null ? null : $this->areas->find($areaId);
        if ($area !== null) {
            $parts[] = ($first === null ? 'to ' : 'in ').$area->name;
        }

        return 'move it'.($parts === [] ? '' : ' '.implode(', ', $parts));
    }

    /**
     * One notice to the instructor who asked, by the channels they choose.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function toInstructor(string $key, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
        );
    }
}
