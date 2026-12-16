<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Sessions\SessionState;
use App\Models\Closures\Closure;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRules;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notice of a closure to instructors (docs/design.md EVT-27, NTF-1, D107). A closure tells no member by
 * a notice of its own: the announcement posted with it does (MSG-12).
 *
 * The instructors of each event the board asked are told by a job pushed in the transaction that declared
 * it, naming the class, its day, the period and the reason, with the session's page on the member's side,
 * where they ask for it to be canceled; an admin decides (D107). It is sent once for its cause, and cannot
 * be switched off.
 */
final readonly class ClosureNotices
{
    /** The instructors of a session the board asked to decide. */
    public const string INSTRUCTOR_ASKED = 'events.closureInstructorAsked';

    /** The parameter that gives the closure's start. */
    public const string FROM = 'from';

    /** The parameter that gives the closure's end. */
    public const string UNTIL = 'until';

    /** The path of a session's page on the member's side, under the frontend's address, before its id. */
    public const string CLASS_PATH = FrontendPaths::PORTAL_TEACHING_SESSION;

    /** How a moment is written in a notice. */
    public const string MOMENT_WORDS = 'l j F Y \a\t g:i a';

    /** How a day is written in a notice. */
    private const string DAY_WORDS = 'l j F Y';

    /** The made-up values of the instructors' notice. */
    private const array INSTRUCTOR_SAMPLES = [
        'name' => 'Sample Person',
        'organization' => 'Organization name',
        'class' => 'Sample class',
        'day' => 'Wednesday 11 September',
        'reason' => 'A storm is coming.',
        'link' => 'https://members.example.org/portal/teaching/h4Tq9ZsL',
        self::FROM => 'Tuesday 10 September at 6:00 pm',
        self::UNTIL => 'Thursday 12 September at 6:00 pm',
    ];

    /**
     * @param  Notifier  $notifier  Sends the instructors' notice.
     * @param  SessionInstructors  $instructors  Who teaches each class.
     * @param  SessionRules  $rules  The session's title.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private Notifier $notifier,
        private SessionInstructors $instructors,
        private SessionRules $rules,
        private SessionDays $days,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The one, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $asked = 'Hello {name}. {organization} is closed from {from} until {until}: {reason} Your class {class} on {day} falls in that time. Decide whether it should be canceled, and if so ask for it to be canceled on the class\'s page: {link}';

        return [
            new NotificationEntry(
                key: self::INSTRUCTOR_ASKED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                group: NotificationGroup::ClassesAndEvents,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('{class} on {day} falls in a closure', $asked), Wording::short($asked)],
                samples: self::INSTRUCTOR_SAMPLES,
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
     * Tell each instructor of one session the board asked to decide, while the closure is not lifted and the
     * session is still published and not canceled. The cause names the closure and the session, so a job run
     * twice tells nobody twice.
     *
     * @param  string  $closureId  The closure's public id.
     * @param  string  $sessionId  The session's public id.
     * @return int How many instructors it was handed to the notifier for.
     */
    public function tellInstructors(string $closureId, string $sessionId): int
    {
        $closure = Closure::query()->where('public_id', $closureId)->first();
        $session = Session::query()->where('public_id', $sessionId)->first();
        if ($closure === null || $closure->lifted_at !== null || $session === null || $session->state() !== SessionState::Published) {
            return 0;
        }
        $people = $this->instructors->of([$session])[$session->id] ?? [];
        if ($people === []) {
            return 0;
        }
        $values = [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'class' => $this->rules->one($session)->title,
            'day' => $this->days->local($session->starts_at)->format(self::DAY_WORDS),
            'reason' => $closure->reason,
            'link' => FrontendLinks::of($this->frontendHome)->to(self::CLASS_PATH.$session->public_id),
            ...$this->period($closure),
        ];
        foreach ($people as $person) {
            $this->notifier->send(self::INSTRUCTOR_ASKED, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, ...$values]), self::INSTRUCTOR_ASKED.'.'.$closure->public_id.'.'.$session->public_id);
        }

        return count($people);
    }
}
