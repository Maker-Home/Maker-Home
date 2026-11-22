<?php

declare(strict_types=1);

namespace App\Http\Resources\Announcements;

use App\Enums\Announcements\PersistentPlaceState;
use App\Enums\Announcements\PersistentPlaceWait;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A persistent place an announcement is kept in from its start to its end, as the API gives it
 * (docs/design.md MSG-12): the messaging plugin that keeps it, the plugin's own id for it, the name the
 * plugin listed for it when the announcement was posted, and where the announcement stands there, worked
 * out at each read. What the place held before and what it holds are other people's text, and never given.
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'place' => 'C0PLACEHOLD', 'name' => 'placeholder-channel', 'state' => 'shown', 'waitingFor' => null, 'failureReason' => null, 'changedInBetween' => false])]
final readonly class AnnouncementPersistentPlace
{
    /**
     * @param  PublicId  $pluginId  The messaging plugin that keeps the place.
     * @param  string  $place  The plugin's own id for the place.
     * @param  string  $name  The name the plugin listed for the place when the announcement was posted, kept as it was then.
     * @param  PersistentPlaceState  $state  Where the announcement stands there: waiting, shown (whole or cut to the room there is), taken down once it has ended, or failed. Derived.
     * @param  ?PersistentPlaceWait  $waitingFor  What it waits for, while it is waiting: its start; room, which the text the place held before and the announcements that started earlier fill; its messaging plugin, which is off or cannot keep it; or the next run of the job that puts it up. Null unless it is waiting. Derived.
     * @param  ?string  $failureReason  Why the place failed, in the plugin's words. Null unless it failed. Derived.
     * @param  bool  $changedInBetween  Whether someone changed the place while it was kept there, before the announcement ended, so it was left as it is. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $place,
        public string $name,
        #[Derived] public PersistentPlaceState $state,
        #[Derived] public ?PersistentPlaceWait $waitingFor,
        #[Derived] public ?string $failureReason,
        #[Derived] public bool $changedInBetween,
    ) {}
}
