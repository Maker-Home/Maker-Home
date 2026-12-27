<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\Notifications\NotificationSwitches;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\Messages\ChangeNotificationRequest;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\TransportDestination as Destination;
use App\Support\Notifications\Wording;
use App\Support\PublicId;

/**
 * One notification of the catalogue, as the API gives it (NTF-1): what its part
 * declares, with its long and its short version as an admin left them. Each version is left out where
 * none of its channels carries it: a notification by email alone has no short version, and one by chat
 * alone no long one. Whether it is on for the whole organization is read with it.
 */
#[Example(['key' => 'registrationConfirmed', 'hook' => null, 'audience' => 'person', 'group' => 'billing', 'roleIds' => [], 'channels' => ['email', 'chatDirectMessage'], 'canBeTurnedOff' => false, 'timing' => 'atOnce', 'enabled' => true])]
final readonly class Notification
{
    /**
     * @param  string  $key  Its key in the catalogue.
     * @param  ?HookName  $hook  The hook that triggers it; null where what triggers it is not a hook.
     * @param  Audience  $audience  Who is told.
     * @param  ?NotificationGroup  $group  The group a person finds it under where they choose how they are told (NTF-3, POR-9), as its part declares it by what the notice is about, for a notice to a role as for one to a person; null for a post to a destination, which nobody chooses for.
     * @param  list<PublicId>  $roleIds  The roles told, where the audience is a role (NTF-5).
     * @param  list<Channel>  $channels  The channels it may use.
     * @param  bool  $canBeTurnedOff  Whether the person can turn it off entirely (NTF-3).
     * @param  Timing  $timing  When it goes.
     * @param  ?NotificationLongVersion  $longVersion  Its long version, which email carries; left out where none of its channels carries it.
     * @param  ?NotificationShortVersion  $shortVersion  Its short version, which a chat message carries; left out where none of its channels carries it.
     * @param  list<TransportDestination>  $destinations  The destinations it is posted to (SLK-5).
     * @param  bool  $enabled  Whether it is on for the whole organization, so is sent (NTF-1, MIG-42): off until an admin turns it on; always true for one that is always enabled.
     * @param  ?bool  $alwaysEnabled  True where it is sent whatever the organization's switches say and has no switch (NTF-1, MIG-42): a notice a person asks for in the moment, such as a sign-in link or a confirmation code, and an admin's own message; left out for every other notification, which an admin turns on or off.
     */
    public function __construct(
        public string $key,
        public ?HookName $hook,
        public Audience $audience,
        public ?NotificationGroup $group,
        public array $roleIds,
        #[AtMost(Channel::class)] public array $channels,
        public bool $canBeTurnedOff,
        public Timing $timing,
        #[MayBeLeftOut] public ?NotificationLongVersion $longVersion,
        #[MayBeLeftOut] public ?NotificationShortVersion $shortVersion,
        #[AtMost(ChangeNotificationRequest::MOST_DESTINATIONS)] public array $destinations,
        public bool $enabled,
        #[MayBeLeftOut] public ?bool $alwaysEnabled,
    ) {}

    /**
     * The answer for a notification as it stands now, as its read gives it.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationRoles  $roles  The roles it tells.
     * @param  NotificationWordings  $wordings  Its wordings and destinations.
     * @param  NotificationSwitches  $switches  Whether it is on.
     */
    public static function read(NotificationEntry $entry, NotificationRoles $roles, NotificationWordings $wordings, NotificationSwitches $switches): self
    {
        return self::of($entry, $roles->roleIdsOf($entry), $wordings->wordingsOf($entry), $wordings->destinationsOf($entry), $switches->isEnabled($entry));
    }

    /**
     * The answer for a notification.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<PublicId>  $roleIds  The roles it tells, for a notification to a role.
     * @param  list<Wording>  $wordings  Its wording in each version its channels carry.
     * @param  list<Destination>  $destinations  Its destinations.
     * @param  bool  $enabled  Whether it is on for the organization.
     */
    public static function of(NotificationEntry $entry, array $roleIds, array $wordings, array $destinations, bool $enabled): self
    {
        $long = null;
        $short = null;
        foreach ($wordings as $wording) {
            match ($wording->version) {
                WordingVersion::Long => $long = NotificationLongVersion::of($entry, $wording),
                WordingVersion::Short => $short = NotificationShortVersion::of($entry, $wording),
            };
        }

        return new self(
            $entry->key,
            $entry->hook,
            $entry->audience,
            $entry->group,
            $roleIds,
            $entry->channels,
            $entry->canBeTurnedOff,
            $entry->timing,
            $long,
            $short,
            array_map(TransportDestination::of(...), $destinations),
            $enabled,
            $entry->alwaysEnabled ? true : null,
        );
    }
}
