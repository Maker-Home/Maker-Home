<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Notifications\Notifier;
use App\Contracts\Sessions\AreaRepository;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Sessions\SessionState;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;
use App\Support\System\AlertHandler;
use Psr\Log\LoggerInterface;

/**
 * The notice to the events role of a class an instructor scheduled (docs/design.md EVT-11, NTF-5): the
 * instructor by name, the class by its title, its day and time, when it ends, its area, and the address of the
 * class's admin page. It goes to the holders of the events role as a notice to a role goes
 * ({@see NotificationRoles}, R211): to every holder but the instructor, then to the other system admins
 * where none of them can be reached. It is no notice to the instructor. It is sent by a job pushed in the
 * transaction that scheduled the class, so a class rolled back tells nobody, and only while the class is
 * still published: one canceled since tells nobody. Each holder is told once for one class.
 */
final readonly class SessionScheduledNotice
{
    /** The notice's key. */
    public const string KEY = 'session.sessionScheduled';

    /** The path of a session's admin page at the frontend, before the session's id. */
    public const string EVENT_PAGE_PATH = FrontendPaths::ADMIN_SESSION;

    /**
     * @param  NotificationCatalogue  $catalogue  The notice.
     * @param  NotificationRoles  $roles  Who holds the events role, and the system admins.
     * @param  ChannelChoice  $channels  Whether a holder can be reached.
     * @param  Notifier  $notifier  Sends it.
     * @param  SessionRepository  $sessions  The session's area.
     * @param  SessionRules  $rules  The session's title, its program's name.
     * @param  AreaRepository  $areas  The area's name.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  Where a notice that reaches nobody is reported.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private NotificationRoles $roles,
        private ChannelChoice $channels,
        private Notifier $notifier,
        private SessionRepository $sessions,
        private SessionRules $rules,
        private AreaRepository $areas,
        private SessionDays $days,
        private FrontendHome $frontendHome,
        private LoggerInterface $log,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @throws \LogicException When the events role is no starting role with a key.
     */
    public static function entry(): NotificationEntry
    {
        $body = '{person} scheduled {class}, from {when} until {until}, in {area}. It is on the calendar now. See it here: {link}';

        return new NotificationEntry(
            key: self::KEY,
            hook: null,
            receivers: null,
            audience: Audience::Role,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('{person} scheduled {class}', 'Hello {name}. '.$body), Wording::short($body)],
            samples: ['name' => 'Sample Person', 'person' => 'Another Person', 'class' => 'Sample program', 'when' => 'Saturday 4 May at 6:00 pm', 'until' => 'Saturday 4 May at 9:00 pm', 'area' => 'Sample area', 'link' => 'https://members.example.org/admin/sessions/h4Tq9ZsL'],
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
        );
    }

    /**
     * Tell the events role of a class an instructor scheduled, where it is still published.
     *
     * @param  string  $sessionId  The session's public id.
     * @param  string  $instructorId  The public id of the instructor who scheduled it, who is not told.
     * @return bool Whether it was handed to the notifier: false for a class gone, or no longer published.
     *
     * @throws MessageNotYetSent When a holder could not be handed it now: the others were, and a call again
     *                           hands it to that one.
     * @throws \LogicException When the notice is not declared, or a transaction is open.
     */
    public function send(string $sessionId, string $instructorId): bool
    {
        $session = Session::query()->where('public_id', $sessionId)->first();
        if ($session === null || $session->state() !== SessionState::Published) {
            return false;
        }
        $entry = $this->catalogue->find(self::KEY) ?? throw new \LogicException('The notice of a class scheduled by an instructor is declared.');
        $instructor = Person::query()->where('public_id', $instructorId)->first();
        $areaKey = $this->sessions->firstAreasOf([$session])[$session->id] ?? null;
        $area = $areaKey === null ? null : ($this->areas->getByKeys([$areaKey])[$areaKey] ?? null);
        $frontend = FrontendLinks::of($this->frontendHome);
        $values = [
            'person' => $instructor->display_name ?? RoleHoldersOfEntry::NOBODY_NAMED,
            'class' => $this->rules->one($session)->title,
            'when' => $this->days->local($session->starts_at)->format('l j F \a\t g:i a'),
            'until' => $this->days->local($session->ends_at)->format('l j F \a\t g:i a'),
            'area' => $area->name ?? 'no area',
            'link' => $frontend->isSet() ? $frontend->to(self::EVENT_PAGE_PATH.$session->public_id) : '',
        ];
        $origin = self::KEY.'.'.$session->public_id;
        [$told, $reached] = RoleHoldersOfEntry::told($this->roles->holdersOf($entry), $this->roles->systemAdmins(...), $instructorId, fn (Person $holder): bool => $this->reaches($entry, $holder));
        if (! $reached) {
            $this->log->error('A notice to a role reaches nobody', [
                'notificationKey' => $entry->key,
                'hookId' => $origin,
                AlertHandler::ABOUT => 'notification '.$entry->key.' of hook '.$origin,
            ]);
        }
        $waiting = null;
        foreach ($told as $holder) {
            try {
                $this->notifier->send(self::KEY, new NotificationTarget(Recipient::person($holder), ['name' => $holder->display_name, ...$values]), $origin);
            } catch (MessageNotYetSent $notYet) {
                $waiting ??= $notYet;
            }
        }
        if ($waiting !== null) {
            throw $waiting;
        }

        return true;
    }

    /**
     * Whether a holder can be reached on any of the notice's channels.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  Person  $holder  The holder.
     */
    private function reaches(NotificationEntry $entry, Person $holder): bool
    {
        foreach ($entry->channels as $channel) {
            if ($this->channels->reaches($channel, Recipient::person($holder))) {
                return true;
            }
        }

        return false;
    }
}
