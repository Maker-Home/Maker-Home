<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\SessionRequests\SessionRequestEnd;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Sessions\SessionDays;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;

/**
 * The three notices of session requests (docs/design.md EVT-17, MSG-2, NTF-5). The person who asked is told
 * when a session of the program is published, ahead of every listing, and when an admin closes the request,
 * with the reason; neither can be turned off, and each goes only while the request still ended as it says.
 * The events role is told of each class suggested, by the hook `sessionRequest.created`, naming the person,
 * the request's id and the area a suggestion names, and the stewards of that area are told too
 * ({@see ProgramSuggestionReceivers}). None carries a link or a secret.
 */
final readonly class SessionRequestNotices
{
    /** A session of the program asked for was published. */
    public const string SCHEDULED = 'sessionRequest.scheduled';

    /** An admin closed the request. */
    public const string CLOSED = 'sessionRequest.closed';

    /** A class was suggested, told to the events role. */
    public const string SUGGESTED = 'sessionRequest.suggested';

    /** The two sent to the person who asked, each with how the request must have ended for it to go. */
    private const array TO_PERSON = [self::SCHEDULED => SessionRequestEnd::Scheduled, self::CLOSED => SessionRequestEnd::Closed];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'program' => 'Sample program',
        'when' => 'Saturday 4 May at 6:00 pm',
        'reason' => 'This class is not offered any more.',
    ];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  SessionRequestReader  $reader  The request as it stands when the notice is sent.
     * @param  SessionDays  $days  The organization's time of a moment.
     */
    public function __construct(
        private Notifier $notifier,
        private SessionRequestReader $reader,
        private SessionDays $days,
    ) {}

    /**
     * The three, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::toPerson(self::SCHEDULED, 'A class you\'re interested in is scheduled: {program}', '{program} is scheduled for {when}. You said you were interested, so you are told first. Register on the calendar while seats are left.'),
            self::toPerson(self::CLOSED, 'Your request for {program} was closed', 'Your request for {program} was closed. {reason}'),
            new NotificationEntry(
                key: self::SUGGESTED,
                hook: HookName::SessionRequestCreated,
                receivers: ProgramSuggestionReceivers::class,
                audience: Audience::Role,
                group: NotificationGroup::ClassesAndEvents,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: true,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [
                    Wording::long('{person} suggested a class', 'Hello {name}. {person} suggested a new class{area} at {organization}. Find it among the session requests: {record}'),
                    Wording::short('{person} suggested a new class{area}. Find it among the session requests: {record}'),
                ],
                samples: [...NoticeValues::SAMPLES, RoleHoldersOfEntry::PERSON => 'Another Person', RoleHoldersOfEntry::RECORD => 'h4Tq9ZsL', ProgramSuggestionReceivers::AREA => ' for the Wood shop'],
                startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
                onlyWhen: ['suggestion' => true],
                namesRecord: 'sessionRequestId',
            ),
        ];
    }

    /**
     * Send one notice to the person who asked, where the request still ended as the notice says.
     *
     * @param  string  $key  {@see SCHEDULED} or {@see CLOSED}.
     * @param  string  $requestId  The request's public id.
     * @return bool Whether it was handed to the notifier: false for a request gone, or no longer ended so.
     *
     * @throws \LogicException For a key that is not one of the two.
     */
    public function send(string $key, string $requestId): bool
    {
        $end = self::TO_PERSON[$key] ?? throw new \LogicException("A session request sends no notice {$key}.");
        $request = $this->reader->find($requestId);
        if ($request === null || $request->ended_as !== $end || $request->ended_at === null) {
            return false;
        }
        $person = Person::query()->whereKey($request->person_id)->first();
        if ($person === null) {
            return false;
        }
        $parameters = ['program' => $this->programName($request)];
        if ($key === self::SCHEDULED) {
            $session = $request->session_id === null ? null : Session::query()->whereKey($request->session_id)->first();
            if ($session === null) {
                return false;
            }
            $parameters['when'] = $this->days->local($session->starts_at)->format('l j F \a\t g:i a');
        } else {
            $parameters['reason'] = (string) $request->end_reason;
        }
        $this->notifier->send($key, new NotificationTarget(Recipient::person($person), $parameters), $key.'.'.$request->public_id.'.'.$request->ended_at->format('U.u'));

        return true;
    }

    /**
     * What a request asks for, as a notice names it: its program's name, or the name of the class suggested.
     *
     * @param  SessionRequest  $request  The request.
     */
    private function programName(SessionRequest $request): string
    {
        $program = $request->program_id === null ? null : Program::query()->whereKey($request->program_id)->first();

        return $program->name ?? (string) $request->suggested_name;
    }

    /**
     * One notice to the person who asked, by email or a chat direct message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function toPerson(string $key, string $subject, string $body): NotificationEntry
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
