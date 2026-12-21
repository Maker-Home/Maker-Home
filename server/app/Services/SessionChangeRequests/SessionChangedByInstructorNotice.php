<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\Notifications\Notifier;
use App\Contracts\Sessions\AreaRepository;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Services\Sessions\SessionScheduledNotice;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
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
 * The two notices to the events role of a class its instructor moved or canceled themselves, while nobody
 * was signed up for it (docs/design.md EVT-11, NTF-5), siblings of the notice of a class an instructor
 * scheduled ({@see SessionScheduledNotice}): the instructor by name, the class by its title, what changed,
 * and the address of the class's admin page. A move says when the class now meets and where; a cancel says
 * when it was to meet and where. Each goes to the holders of the events role as a notice to a role goes
 * ({@see NotificationRoles}): to every holder but the instructor, then to the other system admins where
 * none of them can be reached. It is sent by a job pushed in the transaction that made the change, so a
 * change rolled back tells nobody. A move is told only while the class is not canceled. Each holder is
 * told once for one change.
 */
final readonly class SessionChangedByInstructorNotice
{
    /** The notice of a class its instructor moved. */
    public const string MOVED = 'session.movedByInstructor';

    /** The notice of a class its instructor canceled. */
    public const string CANCELED = 'session.canceledByInstructor';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'person' => 'Another Person', 'class' => 'Sample program', 'when' => 'Saturday 4 May at 6:00 pm', 'until' => 'Saturday 4 May at 9:00 pm', 'area' => 'Sample area', 'link' => 'https://members.example.org/admin/sessions/h4Tq9ZsL'];

    /**
     * @param  NotificationCatalogue  $catalogue  The notices.
     * @param  NotificationRoles  $roles  Who holds the events role, and the system admins.
     * @param  ChannelChoice  $channels  Whether a holder can be reached.
     * @param  Notifier  $notifier  Sends them.
     * @param  SessionRepository  $sessions  The session's areas.
     * @param  SessionRules  $rules  The session's title.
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
     * The two, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::toRole(self::MOVED, '{person} moved {class}', '{person} moved {class}. It now meets from {when} until {until}, in {area}. See it here: {link}'),
            self::toRole(self::CANCELED, '{person} canceled {class}', '{person} canceled {class}, which was to meet from {when} until {until}, in {area}. See it here: {link}'),
        ];
    }

    /**
     * Tell the events role of a change an instructor made themselves, where it still stands.
     *
     * @param  string  $requestId  The public id of the request the change was made at once for.
     * @return bool Whether it was handed to the notifier: false for a request gone or one an admin decided,
     *              and for a class gone, or moved and canceled since.
     *
     * @throws MessageNotYetSent When a holder could not be handed it now: the others were, and a call again
     *                           hands it to that one.
     * @throws \LogicException When a notice is not declared.
     */
    public function send(string $requestId): bool
    {
        $request = SessionChangeRequest::query()->where('public_id', $requestId)->first();
        if ($request === null || ! $request->automatic()) {
            return false;
        }
        $session = Session::query()->whereKey($request->session_id)->first();
        if ($session === null || ($request->type === SessionChangeRequestType::Move && $session->canceled_at !== null)) {
            return false;
        }
        $key = $request->type === SessionChangeRequestType::Move ? self::MOVED : self::CANCELED;
        $entry = $this->catalogue->find($key) ?? throw new \LogicException('The notice of a class changed by its instructor is declared.');
        $instructor = Person::query()->whereKey($request->requested_by_person_id)->first();
        $areaKey = $this->sessions->firstAreasOf([$session])[$session->id] ?? null;
        $area = $areaKey === null ? null : ($this->areas->getByKeys([$areaKey])[$areaKey] ?? null);
        $frontend = FrontendLinks::of($this->frontendHome);
        $values = [
            'person' => $instructor->display_name ?? RoleHoldersOfEntry::NOBODY_NAMED,
            'class' => $this->rules->one($session)->title,
            'when' => $this->days->local($session->starts_at)->format('l j F \a\t g:i a'),
            'until' => $this->days->local($session->ends_at)->format('l j F \a\t g:i a'),
            'area' => $area->name ?? 'no area',
            'link' => $frontend->isSet() ? $frontend->to(SessionScheduledNotice::EVENT_PAGE_PATH.$session->public_id) : '',
        ];
        $origin = $key.'.'.$request->public_id;
        [$told, $reached] = RoleHoldersOfEntry::told($this->roles->holdersOf($entry), $this->roles->systemAdmins(...), $instructor?->public_id, fn (Person $holder): bool => $this->reaches($entry, $holder));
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
                $this->notifier->send($key, new NotificationTarget(Recipient::person($holder), ['name' => $holder->display_name, ...$values]), $origin);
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

    /**
     * One notice to the events role.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     *
     * @throws \LogicException When the events role is no starting role with a key.
     */
    private static function toRole(string $key, string $subject, string $body): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Role,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: true,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, 'Hello {name}. '.$body), Wording::short($body)],
            samples: self::SAMPLES,
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::EVENTS) ?? throw new \LogicException('The events role is a starting role with a key.')],
        );
    }
}
