<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Notifications\WordingVersion;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\TransportDestination as Destination;
use App\Support\Notifications\Wording;
use App\Support\PublicId;

/**
 * One notification of the catalogue, as the API gives it (docs/design.md NTF-1, D201): what its part
 * declares, with its long and its short version as an admin left them. Each version is left out where
 * none of its channels carries it: a notification by email alone has no short version, and one by chat
 * alone no long one.
 */
final readonly class Notification
{
    /**
     * @param  string  $key  Its key in the catalogue.
     * @param  ?HookName  $hook  The hook that triggers it; null where what triggers it is not a hook.
     * @param  Audience  $audience  Who is told.
     * @param  ?NotificationGroup  $group  The group a person finds it under where they choose how they are told (NTF-3, POR-9): its part's for a notice to the person concerned or the payer, the group of a role's notices for one to a role; null for a post to a destination, which nobody chooses for.
     * @param  list<PublicId>  $roleIds  The roles told, where the audience is a role (NTF-5).
     * @param  list<Channel>  $channels  The channels it may use.
     * @param  bool  $canBeTurnedOff  Whether the person can turn it off entirely (NTF-3).
     * @param  Timing  $timing  When it goes.
     * @param  ?NotificationLongVersion  $longVersion  Its long version, which email carries; left out where none of its channels carries it.
     * @param  ?NotificationShortVersion  $shortVersion  Its short version, which a chat message carries; left out where none of its channels carries it.
     * @param  list<TransportDestination>  $destinations  The destinations it is posted to (SLK-5).
     * @param  ?bool  $alwaysSent  True where it is sent whatever its group says, while the group is off for the organization too (NTF-1, MIG-42): a notice a person asks for in the moment, such as a sign-in link or a confirmation code, an admin's own message, and a post to a destination, which is in no group; left out for every other notice, which is sent only while its group is on.
     */
    public function __construct(
        public string $key,
        public ?HookName $hook,
        public Audience $audience,
        public ?NotificationGroup $group,
        public array $roleIds,
        public array $channels,
        public bool $canBeTurnedOff,
        public Timing $timing,
        #[MayBeLeftOut] public ?NotificationLongVersion $longVersion,
        #[MayBeLeftOut] public ?NotificationShortVersion $shortVersion,
        public array $destinations,
        #[MayBeLeftOut] public ?bool $alwaysSent,
    ) {}

    /**
     * The answer for a notification as it stands now, as its read gives it.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationRoles  $roles  The roles it tells.
     * @param  NotificationWordings  $wordings  Its wordings and destinations.
     */
    public static function read(NotificationEntry $entry, NotificationRoles $roles, NotificationWordings $wordings): self
    {
        return self::of($entry, $roles->roleIdsOf($entry), $wordings->wordingsOf($entry), $wordings->destinationsOf($entry));
    }

    /**
     * The answer for a notification.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<PublicId>  $roleIds  The roles it tells, for a notification to a role.
     * @param  list<Wording>  $wordings  Its wording in each version its channels carry.
     * @param  list<Destination>  $destinations  Its destinations.
     */
    public static function of(NotificationEntry $entry, array $roleIds, array $wordings, array $destinations): self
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
            $entry->alwaysSent() ? true : null,
        );
    }
}
