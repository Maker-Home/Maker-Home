<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\SharedPlace as Place;
use App\Support\Notifications\Wording;
use App\Support\PublicId;

/**
 * One notification of the catalogue, as the API gives it (docs/design.md NTF-1): what its part declares,
 * with its wording as an admin left it.
 */
final readonly class Notification
{
    /**
     * @param  string  $key  Its key in the catalogue.
     * @param  ?HookName  $hook  The hook that triggers it; null where what triggers it is not a hook.
     * @param  Audience  $audience  Who is told.
     * @param  list<PublicId>  $roleIds  The roles told, where the audience is a role (NTF-5).
     * @param  list<Channel>  $channels  The channels it may use.
     * @param  bool  $canBeTurnedOff  Whether the person can turn it off entirely (NTF-3).
     * @param  Timing  $timing  When it goes.
     * @param  list<NotificationWording>  $wording  Its wording for each channel.
     * @param  list<SharedPlace>  $sharedPlaces  The shared places it is posted to (SLK-5).
     */
    public function __construct(
        public string $key,
        public ?HookName $hook,
        public Audience $audience,
        public array $roleIds,
        public array $channels,
        public bool $canBeTurnedOff,
        public Timing $timing,
        public array $wording,
        public array $sharedPlaces,
    ) {}

    /**
     * The answer for a notification.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<PublicId>  $roleIds  The roles it tells, for a notification to a role.
     * @param  list<Wording>  $wordings  Its wording on each channel.
     * @param  list<Place>  $places  Its shared places.
     */
    public static function of(NotificationEntry $entry, array $roleIds, array $wordings, array $places): self
    {
        return new self(
            $entry->key,
            $entry->hook,
            $entry->audience,
            $roleIds,
            $entry->channels,
            $entry->canBeTurnedOff,
            $entry->timing,
            array_map(NotificationWording::of(...), $wordings),
            array_map(SharedPlace::of(...), $places),
        );
    }
}
