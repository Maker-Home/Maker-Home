<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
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
 * The notice to the events role of a class that starts within the setting `teacherNeededWarningDays` and
 * still has no instructor (docs/design.md EVT-18, W-51 step 5, NTF-5): the class by its title and its
 * first start, and the address of its admin page, where it is given a teacher or canceled. It goes to the
 * holders of the events role as a notice to a role goes ({@see NotificationRoles}, R211). It is sent by a
 * job pushed in the transaction that claims the warning, and only while the class still needs a teacher.
 */
final readonly class TeacherNeededWarning
{
    /** The notice's key. */
    public const string KEY = 'session.teacherNeededSoon';

    /** The path of a session's admin page at the frontend, before the session's id. */
    public const string EVENT_PAGE_PATH = FrontendPaths::ADMIN_SESSION;

    /**
     * @param  NotificationCatalogue  $catalogue  The notice.
     * @param  NotificationRoles  $roles  Who holds the events role, and the system admins.
     * @param  ChannelChoice  $channels  Whether a holder can be reached.
     * @param  Notifier  $notifier  Sends it.
     * @param  TeacherNeeds  $needs  Whether the class still needs a teacher, and its first start.
     * @param  SessionRules  $rules  The session's title.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  Where a notice that reaches nobody is reported.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private NotificationRoles $roles,
        private ChannelChoice $channels,
        private Notifier $notifier,
        private TeacherNeeds $needs,
        private SessionRules $rules,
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
        $body = '{class} starts {start} and has no instructor yet. Find it a teacher, or cancel it: {link}';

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
            defaults: [Wording::long('{class} has no instructor yet', 'Hello {name}. '.$body), Wording::short($body)],
            samples: ['name' => 'Sample Person', 'class' => 'Sample class', 'start' => 'Saturday 4 May at 6:00 pm', 'link' => 'https://members.example.org/admin/sessions/h4Tq9ZsL'],
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
        );
    }

    /**
     * Tell the events role that a class still has no instructor, where it still needs a teacher.
     *
     * @param  string  $sessionId  The session's public id.
     * @return bool Whether it was handed to the notifier: false for a class gone, or that needs no teacher now.
     *
     * @throws MessageNotYetSent When a holder could not be handed it now: the others were, and a call again
     *                           hands it to that one.
     * @throws \LogicException When the notice is not declared.
     */
    public function send(string $sessionId): bool
    {
        $session = Session::query()->where('public_id', $sessionId)->first();
        if ($session === null || ! $this->needs->classNeedsOne($session)) {
            return false;
        }
        $entry = $this->catalogue->find(self::KEY) ?? throw new \LogicException('The notice of a class with no instructor close to its start is declared.');
        $first = $this->needs->firstStart($session);
        $frontend = FrontendLinks::of($this->frontendHome);
        $values = [
            'class' => $this->rules->one($session)->title,
            'start' => $this->days->local($first)->format('l j F \a\t g:i a'),
            'link' => $frontend->isSet() ? $frontend->to(self::EVENT_PAGE_PATH.$session->public_id) : '',
        ];
        $origin = self::KEY.'.'.$session->public_id;
        [$told, $reached] = RoleHoldersOfEntry::told($this->roles->holdersOf($entry), $this->roles->systemAdmins(...), null, fn (Person $holder): bool => $this->reaches($entry, $holder));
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
