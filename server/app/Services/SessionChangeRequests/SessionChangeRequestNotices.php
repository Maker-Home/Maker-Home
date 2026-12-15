<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\Notifications\Notifier;
use App\Contracts\Sessions\AreaRepository;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The two notices of a request to move or cancel a class (docs/design.md EVT-11, MSG-2, NTF-5): the
 * instructor who asked is told when an admin approves it, that it is done, and when an admin declines it,
 * with the admin's words. Each names the class and what was asked, goes by the person's choice of channels,
 * cannot be turned off, and goes only while the request still stands as it says. Neither carries a link or
 * a secret.
 */
final readonly class SessionChangeRequestNotices
{
    /** An admin approved the request, and the change is made. */
    public const string APPROVED = 'sessionChangeRequest.approved';

    /** An admin declined the request. */
    public const string DECLINED = 'sessionChangeRequest.declined';

    /** Each notice, with the state the request must be in for it to go. */
    private const array STATES = [self::APPROVED => SessionChangeRequestState::Approved, self::DECLINED => SessionChangeRequestState::Declined];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'class' => 'Sample class',
        'asked' => 'move it to Saturday 4 May at 6:00 pm, in Sample area',
        'reason' => 'That area is booked that evening.',
    ];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  SessionRules  $rules  The session's title.
     * @param  AreaRepository  $areas  The area a move asks.
     * @param  SessionDays  $days  The organization's time of a moment.
     */
    public function __construct(
        private Notifier $notifier,
        private SessionRules $rules,
        private AreaRepository $areas,
        private SessionDays $days,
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
        $request = SessionChangeRequest::query()->where('public_id', $requestId)->first();
        if ($request === null || $request->state !== $state || $request->decided_at === null) {
            return false;
        }
        $person = Person::query()->whereKey($request->requested_by_person_id)->first();
        $session = Session::query()->whereKey($request->session_id)->first();
        if ($person === null || $session === null) {
            return false;
        }
        $parameters = ['class' => $this->rules->one($session)->title, 'asked' => $this->asked($request)];
        if ($key === self::DECLINED) {
            $parameters['reason'] = (string) $request->decline_reason;
        }
        $this->notifier->send($key, new NotificationTarget(Recipient::person($person), $parameters), $key.'.'.$request->public_id);

        return true;
    }

    /**
     * What a request asked, as a notice says it after "You asked to".
     *
     * @param  SessionChangeRequest  $request  The request.
     */
    private function asked(SessionChangeRequest $request): string
    {
        if ($request->type === SessionChangeRequestType::Cancel) {
            return 'cancel it';
        }
        $parts = [];
        $first = $request->starts_at;
        if ($first !== null) {
            $parts[] = 'to '.$this->days->local($first)->format('l j F \a\t g:i a');
        }
        // The place as the calendar gives it: the first area asked.
        $areaId = ($request->areas ?? [])[0]['areaId'] ?? null;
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
