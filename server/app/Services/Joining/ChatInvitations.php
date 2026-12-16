<?php

declare(strict_types=1);

namespace App\Services\Joining;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\Notifications\Notifier;
use App\Enums\Integrations\Capability;
use App\Enums\Notifications\Channel;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\ChatAccountMatches;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\AlertHandler;
use Psr\Log\LoggerInterface;

/**
 * A new member invited to the chat workspace at joining (docs/design.md SLK-3, SLK-2, P8): the person's
 * chat account is first looked for by their email address, as when they gain a sign-in address; where a
 * chat transport is in use and the person still has no account there, the holders of the membership role
 * are sent a notice with the person's name and email address, to invite them by hand. No invitation is
 * made through a transport. Once the person accepts, the run that matches accounts every ten minutes ties
 * their account.
 *
 * With no chat transport in use nothing is asked and nothing is sent. The notice goes as a notice to a
 * role does (R211): to every holder but the person who caused the joining, then to the other system
 * admins where none of them can be reached. Each holder is told once for one joining at one transport,
 * so a joining handed over twice tells nobody twice.
 */
final readonly class ChatInvitations
{
    /** The path of a person's page at the frontend, before the person's id. */
    public const string PERSON_PAGE_PATH = FrontendPaths::ADMIN_PERSON;

    /**
     * @param  PluginRegistry  $registry  The chat transports in use.
     * @param  ChatAccountMatches  $matches  Looks the person's account up by their email address.
     * @param  ChatAccounts  $accounts  The person's accounts at each transport.
     * @param  NotificationCatalogue  $catalogue  The notice.
     * @param  NotificationRoles  $roles  Who holds the membership role, and the system admins.
     * @param  ChannelChoice  $channels  Whether a holder can be reached.
     * @param  Notifier  $notifier  Sends the notice.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ChatAccountMatches $matches,
        private ChatAccounts $accounts,
        private NotificationCatalogue $catalogue,
        private NotificationRoles $roles,
        private ChannelChoice $channels,
        private Notifier $notifier,
        private FrontendHome $frontendHome,
        private LoggerInterface $log,
    ) {}

    /**
     * Look the person's chat accounts up, then ask the membership role to invite them at each chat
     * transport in use where they still have none.
     *
     * @param  Person  $person  The person who joined.
     * @param  string  $origin  The public id of the joining's hook: what makes a repeat a repeat.
     * @param  ?string  $causedBy  The public id of the person who caused the joining, who is not told; null for none.
     * @return ?int How many transports the role was asked to invite the person at; null when a transport at
     *              which the person holds a match could not be asked now, or a notice could not be handed
     *              over now, so the work is tried again.
     */
    public function inviteAtJoining(Person $person, string $origin, ?string $causedBy): ?int
    {
        $transports = $this->chatTransports();
        if ($transports === []) {
            return 0;
        }
        $matched = $this->matches->matchPerson($person);
        $email = $this->matches->matchAddress($person);
        if ($email === null) {
            $this->log->info('A new member has no address they are known by, so nobody is asked to invite them to chat', ['personId' => $person->public_id]);

            return $matched === null ? null : 0;
        }
        $held = array_map(static fn (ChatAccount $account): int => $account->plugin_id, $this->accounts->getAccounts($person));
        $asked = 0;
        $waits = $matched === null;
        foreach ($transports as $plugin) {
            if (in_array($plugin->recordId, $held, true)) {
                continue;
            }
            $waits = ! $this->askRole($person, $email, $plugin, $origin, $causedBy) || $waits;
            $asked++;
        }

        return $waits ? null : $asked;
    }

    /**
     * Send the notice about the person at one transport to every holder of the membership role who is
     * told.
     *
     * @param  Person  $person  The person who joined.
     * @param  string  $email  The address they are known by.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $origin  The joining's hook.
     * @param  ?string  $causedBy  The person who caused the joining.
     * @return bool Whether every holder told was handed it.
     */
    private function askRole(Person $person, string $email, InstalledPlugin $plugin, string $origin, ?string $causedBy): bool
    {
        $entry = $this->catalogue->find(JoiningNotices::INVITE_TO_CHAT) ?? throw new \LogicException('The notice to invite a new member to chat is declared.');
        [$told, $reached] = RoleHoldersOfEntry::told($this->roles->holdersOf($entry), $this->roles->systemAdmins(...), $causedBy, fn (Person $holder): bool => $this->reaches($entry, $holder));
        if (! $reached) {
            $this->log->error('A notice to a role reaches nobody', [
                'notificationKey' => $entry->key,
                'hookId' => $origin,
                AlertHandler::ABOUT => 'notification '.$entry->key.' of hook '.$origin,
            ]);
        }
        $values = [
            'name' => $person->display_name,
            'chatService' => $plugin->name(),
            'emailAddress' => $email,
            'link' => $this->link($person),
        ];
        $handed = true;
        foreach ($told as $holder) {
            try {
                $this->notifier->send(JoiningNotices::INVITE_TO_CHAT, new NotificationTarget(Recipient::person($holder), $values), $origin.'.'.$plugin->id->value);
            } catch (MessageNotYetSent) {
                $this->log->warning('An admin could not be asked now to invite a new member to chat; it is tried again', ['personId' => $person->public_id, 'adminPersonId' => $holder->public_id]);
                $handed = false;
            }
        }

        return $handed;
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
     * The transports in use that carry chat, each with its record.
     *
     * @return list<InstalledPlugin>
     */
    private function chatTransports(): array
    {
        return array_values(array_filter(
            $this->registry->ofCapability(Capability::MessageTransportInterface),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null && MessageTransports::carries($plugin, Channel::ChatDirectMessage),
        ));
    }

    /**
     * The link to the person's page at the frontend, where an admin ties an account by hand; empty while
     * no first-party frontend is registered.
     *
     * @param  Person  $person  The person.
     */
    private function link(Person $person): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return $frontend->isSet() ? $frontend->to(self::PERSON_PAGE_PATH.$person->public_id) : '';
    }
}
