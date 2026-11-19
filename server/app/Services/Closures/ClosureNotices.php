<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Events\EventState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Enums\Notifications\Timing;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRules;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The notices of a closure (docs/design.md EVT-27, NTF-1, NTF-3, MSG-9, SLK-5, D107).
 *
 * Every member in good standing or in grace is told of a closure declared and of one lifted, by email,
 * direct message and text: the email carries the board's announcement whole, and a direct message and a
 * text the period and the reason. They are caused by the hooks `closure.declared` and `closure.lifted`,
 * so they are sent in the worker, a page of members at a time, and never in the request
 * ({@see MembersOfClosure}). Nobody is told "closed" once the closure is lifted: that is checked as each
 * message is sent ({@see ClosureStillDeclared}). They are about a closure, so a person cannot switch them off
 * entirely. A post to the shared places an admin sets goes for each of the two ({@see ClosurePlaces}).
 * The instructors of each event the board asked are told by a job pushed in the transaction that declared
 * it, naming the class, its day, the period and the reason, with the class's page on the member's side,
 * where they ask for it to be canceled; an admin decides (D107). Each is sent once for its cause.
 */
final readonly class ClosureNotices
{
    /** A closure declared, to every member. */
    public const string CLOSED = TextNotice::Closure->value;

    /** A closure lifted, to every member. */
    public const string LIFTED = TextNotice::ClosureLifted->value;

    /** A closure declared, to the shared places set for it. */
    public const string CLOSED_TO_CHANNEL = 'events.closureToChannel';

    /** A closure lifted, to the shared places set for it. */
    public const string LIFTED_TO_CHANNEL = 'events.closureLiftedToChannel';

    /** The instructors of an event the board asked to decide. */
    public const string INSTRUCTOR_ASKED = 'events.closureInstructorAsked';

    /** The parameter that gives the closure's start. */
    public const string FROM = 'from';

    /** The parameter that gives the closure's end. */
    public const string UNTIL = 'until';

    /** The parameter that carries the board's announcement. */
    public const string ANNOUNCEMENT = 'announcement';

    /** The parameter that gives the closure's reason. */
    public const string REASON = 'reason';

    /** The path of a class's page on the member's side, under the frontend's address, before its id. */
    public const string CLASS_PATH = '/portal/teaching/';

    /** How a moment is written in a notice. */
    public const string MOMENT_WORDS = 'l j F Y \a\t g:i a';

    /** How a day is written in a notice. */
    private const string DAY_WORDS = 'l j F Y';

    /** The made-up values of the period and the announcement. */
    private const array CLOSURE_SAMPLES = [
        self::FROM => 'Tuesday 10 September at 6:00 pm',
        self::UNTIL => 'Thursday 12 September at 6:00 pm',
        self::ANNOUNCEMENT => 'The board\'s announcement.',
        ClosureStillDeclared::CLOSURE => 'Cl7mZx2NvR9tLb4WpY8sHd',
    ];

    /** The made-up values of the instructors' notice. */
    private const array INSTRUCTOR_SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'class' => 'Sample class',
        'day' => 'Wednesday 11 September',
        'reason' => 'A storm is coming.',
        'link' => 'https://members.example.org/portal/teaching/h4Tq9ZsLw2RxK7nVb5McJp',
        self::FROM => 'Tuesday 10 September at 6:00 pm',
        self::UNTIL => 'Thursday 12 September at 6:00 pm',
    ];

    /**
     * @param  Notifier  $notifier  Sends the instructors' notice.
     * @param  EventInstructors  $instructors  Who teaches each class.
     * @param  EventRules  $rules  The class's title.
     * @param  EventDays  $days  The organization's time of a moment.
     * @param  SettingsReader  $settings  The organization's name and the frontend's address.
     */
    public function __construct(
        private Notifier $notifier,
        private EventInstructors $instructors,
        private EventRules $rules,
        private EventDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The five, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $closed = '{organization} is closed from {from} until {until}. {announcement}';
        $lifted = '{organization} is open again. {announcement}';
        $asked = 'Hello {name}. {organization} is closed from {from} until {until}: {reason} Your class {class} on {day} falls in that time. Decide whether it should be canceled, and if so ask for it to be canceled on the class\'s page: {link}';
        $memberSamples = [...NoticeValues::SAMPLES, ...self::CLOSURE_SAMPLES, self::REASON => self::INSTRUCTOR_SAMPLES[self::REASON]];
        $placeSamples = ['organization' => NoticeValues::SAMPLES['organization'], ...self::CLOSURE_SAMPLES];

        return [
            self::toMembers(self::CLOSED, HookName::ClosureDeclared, '{organization} is closed from {from} until {until}', 'Hello {name}. '.$closed, '{organization} is closed from {from} until {until}: {reason}', $memberSamples, ClosureStillDeclared::class),
            self::toMembers(self::LIFTED, HookName::ClosureLifted, '{organization} is open again', 'Hello {name}. '.$lifted, '{organization} is open again after the closure from {from} until {until}: {reason}', $memberSamples, null),
            self::toPlaces(self::CLOSED_TO_CHANNEL, HookName::ClosureDeclared, $closed, $placeSamples, ClosureStillDeclared::class),
            self::toPlaces(self::LIFTED_TO_CHANNEL, HookName::ClosureLifted, $lifted, $placeSamples, null),
            new NotificationEntry(
                key: self::INSTRUCTOR_ASKED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('{class} on {day} falls in a closure', $asked), Wording::short($asked)],
                samples: self::INSTRUCTOR_SAMPLES,
                typedParameters: NoticeValues::TYPED,
            ),
        ];
    }

    /**
     * The period's words: its start and its end, in the organization's time.
     *
     * @param  Closure  $closure  The closure.
     * @return array{from: string, until: string}
     */
    public function period(Closure $closure): array
    {
        return [
            self::FROM => $this->days->local($closure->starts_at)->format(self::MOMENT_WORDS),
            self::UNTIL => $this->days->local($closure->ends_at)->format(self::MOMENT_WORDS),
        ];
    }

    /**
     * Tell each instructor of one event the board asked to decide, while the closure is not lifted and the
     * event is still published and not canceled. The cause names the closure and the event, so a job run
     * twice tells nobody twice.
     *
     * @param  string  $closureId  The closure's public id.
     * @param  string  $eventId  The event's public id.
     * @return int How many instructors it was handed to the notifier for.
     */
    public function tellInstructors(string $closureId, string $eventId): int
    {
        $closure = Closure::query()->where('public_id', $closureId)->first();
        $event = Event::query()->where('public_id', $eventId)->first();
        if ($closure === null || $closure->lifted_at !== null || $event === null || $event->state() !== EventState::Published) {
            return 0;
        }
        $people = $this->instructors->of([$event])[$event->id] ?? [];
        if ($people === []) {
            return 0;
        }
        $first = EventMeeting::query()->where('event_id', $event->id)->where('ends_at', '>', $closure->starts_at)->where('starts_at', '<', $closure->ends_at)->min('starts_at');
        $values = [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'class' => $this->rules->one($event)->title,
            'day' => is_string($first) ? $this->days->local(CarbonImmutable::parse($first))->format(self::DAY_WORDS) : 'its day',
            'reason' => $closure->reason,
            'link' => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::CLASS_PATH.$event->public_id,
            ...$this->period($closure),
        ];
        foreach ($people as $person) {
            $this->notifier->send(self::INSTRUCTOR_ASKED, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, ...$values]), self::INSTRUCTOR_ASKED.'.'.$closure->public_id.'.'.$event->public_id);
        }

        return count($people);
    }

    /**
     * A notice to every member of a closure, by the person's choice of channels, text among them. The email
     * carries the announcement whole; the short version, which a direct message and a text carry, says the
     * period and the reason alone, so it fits a text however long the announcement is (NTF-1).
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its email's body.
     * @param  string  $short  Its short version.
     * @param  array<string, string>  $samples  Its made-up values.
     * @param  ?class-string<ClosureStillDeclared>  $reason  The check that it should still go; null when it always should.
     */
    private static function toMembers(string $key, HookName $hook, string $subject, string $body, string $short, array $samples, ?string $reason): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: MembersOfClosure::class,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage, Channel::Text],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($short)],
            samples: $samples,
            reason: $reason,
            typedParameters: NoticeValues::TYPED,
        );
    }

    /**
     * A post of a closure to the shared places an admin sets.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $short  Its words.
     * @param  array<string, string>  $samples  Its made-up values.
     * @param  ?class-string<ClosureStillDeclared>  $reason  The check that it should still go; null when it always should.
     */
    private static function toPlaces(string $key, HookName $hook, string $short, array $samples, ?string $reason): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: ClosurePlaces::class,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short($short)],
            samples: $samples,
            reason: $reason,
        );
    }
}
