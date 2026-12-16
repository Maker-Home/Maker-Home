<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\NotificationReceivers;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Notifications\NoticeValues;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRules;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told that a session's attendance is due (docs/design.md EVT-24, NTF-1): each person who teaches
 * the event the hook `session.attendanceDue` names, with the session's title, its first day, and the address
 * of its roster on the member's side, where the attendance is submitted. The notice is sent after the
 * hook, so the session is read as it stands now: nobody is told of a session gone, canceled, or whose
 * attendance was submitted since. An instructor whose reach over the session has ended, the organization's
 * days after it ended (EVT-11), is told no more, since they can no longer submit it; the list of
 * the events role keeps the task. A session nobody teaches tells nobody.
 */
final readonly class InstructorsOfAttendanceDue implements NotificationReceivers
{
    /** The parameter that names the class. */
    public const string CLASS_TITLE = 'class';

    /** The parameter that gives the class's first day. */
    public const string DAY = 'day';

    /** The parameter that gives the address of the session's roster. */
    public const string LINK = 'link';

    /** The path of a session's roster on the member's side, under the frontend's address, before its id. */
    public const string ROSTER_PATH = FrontendPaths::PORTAL_TEACHING_SESSION;

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  SessionInstructors  $instructors  Who teaches the session.
     * @param  SessionRules  $rules  The session's title.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SessionInstructors $instructors,
        private SessionRules $rules,
        private SessionDays $days,
        private NoticeValues $values,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * Each instructor who still reaches the class, where the session's attendance is still not submitted.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no session.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $sessionId = $hook->ids['sessionId'] ?? throw new \LogicException("The hook {$hook->name->value} names no event, so the notification {$entry->key} has nobody to tell.");
        $session = Session::query()->where('public_id', $sessionId)->first();
        if ($session === null || $session->canceled_at !== null || $session->attendance_submitted_at !== null) {
            return [];
        }
        $people = array_values(array_filter($this->instructors->of([$session])[$session->id] ?? [], fn (Person $person): bool => $this->instructors->taughtBy($person, [$session]) !== []));
        if ($people === []) {
            return [];
        }
        $values = [
            self::CLASS_TITLE => $this->rules->one($session)->title,
            self::DAY => $this->days->local($session->starts_at)->format(self::DAY_WORDS),
            self::LINK => FrontendLinks::of($this->frontendHome)->to(self::ROSTER_PATH.$session->public_id),
        ];
        $targets = [];
        foreach ($people as $person) {
            $targets[] = new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
        }

        return $targets;
    }
}
