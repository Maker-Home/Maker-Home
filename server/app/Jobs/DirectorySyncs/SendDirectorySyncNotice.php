<?php

declare(strict_types=1);

namespace App\Jobs\DirectorySyncs;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Enums\Notifications\Audience;
use App\Jobs\JobQueue\QueuedJob;
use App\Models\People\Person;
use App\Services\DirectorySyncs\DirectorySyncRuns;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\SignInPages\FrontendHome;
use App\Support\DirectorySyncs\DirectorySyncNotices;
use App\Support\FrontendLinks;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use Psr\Log\LoggerInterface;

/**
 * Sends one notice of a directory sync about a person (docs/design.md SLK-4, SLK-9, NTF-5, R211):
 * pushed by the run that removed the person, or that the chat service refused a change for. A notice to
 * the person goes to them; one to the role goes to every holder of the role the notice names, or, where
 * none of them can be reached, to the system admins who can be, each with the person's name and a link
 * to their page at the frontend. The person is read again here, so their name is never in the queue, and
 * a person merged into another since is the person kept. The origin names the session, so a try again
 * tells nobody twice, and a notice that cannot be handed over now makes the job try again.
 */
final class SendDirectorySyncNotice extends QueuedJob
{
    /**
     * @param  string  $key  The notice's key in the catalogue.
     * @param  string  $personId  The public id of the person it is about.
     * @param  array<string, string>  $values  The channel's values: its name, and who it is for or the chat service.
     * @param  string  $origin  What makes a repeat a repeat.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $personId,
        public readonly array $values,
        public readonly string $origin,
    ) {}

    /**
     * Send it.
     *
     * @param  Notifier  $notifier  Sends each message.
     * @param  NotificationCatalogue  $catalogue  The notice.
     * @param  PersonRepository  $people  The person it is about.
     * @param  NotificationRoles  $roles  Who holds the role, and the system admins.
     * @param  ChannelChoice  $channels  Whether a holder can be reached.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  Says a notice waits or reaches nobody.
     *
     * @throws \LogicException When the notice is not in the catalogue.
     * @throws MessageNotYetSent When a message cannot be handed over now: the job is tried again.
     */
    public function handle(Notifier $notifier, NotificationCatalogue $catalogue, PersonRepository $people, NotificationRoles $roles, ChannelChoice $channels, FrontendHome $frontendHome, LoggerInterface $log): void
    {
        $entry = $catalogue->find($this->key) ?? throw new \LogicException("No notice has the key {$this->key}.");
        $kept = $people->resolveMergedIds([$this->personId])[$this->personId] ?? $this->personId;
        $person = $people->find($kept);
        if ($person === null) {
            $log->warning('A directory sync\'s notice names nobody on record; nothing is sent', ['notificationKey' => $this->key]);

            return;
        }
        if ($entry->audience !== Audience::Role) {
            $notifier->send($this->key, new NotificationTarget(Recipient::person($person), $this->values), $this->origin);

            return;
        }
        $frontend = FrontendLinks::of($frontendHome);
        $values = [...$this->values, DirectorySyncNotices::PERSON => $person->display_name, 'link' => $frontend->isSet() ? $frontend->to(DirectorySyncRuns::PERSON_PAGE_PATH.$person->public_id) : ''];
        $reaches = static function (Person $holder) use ($entry, $channels): bool {
            foreach ($entry->channels as $channel) {
                if ($channels->reaches($channel, Recipient::person($holder))) {
                    return true;
                }
            }

            return false;
        };
        [$told, $reached] = RoleHoldersOfEntry::told($roles->holdersOf($entry), $roles->systemAdmins(...), null, $reaches);
        if (! $reached) {
            $log->error('A directory sync\'s notice to a role reaches nobody', ['notificationKey' => $this->key, 'personId' => $person->public_id]);
        }
        $waiting = null;
        foreach ($told as $holder) {
            try {
                $notifier->send($this->key, new NotificationTarget(Recipient::person($holder), $values), $this->origin);
            } catch (MessageNotYetSent $notYet) {
                $waiting = $notYet;
            }
        }
        if ($waiting !== null) {
            throw $waiting;
        }
    }
}
