<?php

declare(strict_types=1);

namespace App\Http\Resources\Announcements;

use App\Enums\Announcements\PinState;
use App\Enums\Announcements\PinWait;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A pinned destination an announcement is kept in from its start to its end, as the API gives it
 * (docs/design.md MSG-12): the messaging plugin that keeps it, the plugin's own id for it, the name the
 * plugin listed for it when the announcement was posted, and where the announcement stands there, worked
 * out at each read. What the destination held before and what it holds are other people's text, and never given.
 */
#[Example(['pluginId' => 'Tb4WpY8sHdKq7mZx2NvR9t', 'destination' => 'C0PLACEHOLD', 'name' => 'placeholder-channel', 'state' => 'shown', 'waitingFor' => null, 'failureReason' => null, 'changedInBetween' => false])]
final readonly class AnnouncementPin
{
    /**
     * @param  PublicId  $pluginId  The messaging plugin that keeps the destination.
     * @param  string  $destination  The plugin's own id for the destination.
     * @param  string  $name  The name the plugin listed for the destination when the announcement was posted, kept as it was then.
     * @param  PinState  $state  Where the announcement stands there: waiting, shown (whole or cut to the room there is), taken down once it has ended, or failed. Derived.
     * @param  ?PinWait  $waitingFor  What it waits for, while it is waiting: its start; room, which the text the destination held before and the announcements that started earlier fill; its messaging plugin, which is off or cannot keep it; or the next run of the job that puts it up. Null unless it is waiting. Derived.
     * @param  ?string  $failureReason  Why the destination failed, in the plugin's words. Null unless it failed. Derived.
     * @param  bool  $changedInBetween  Whether someone changed the destination while it was kept there, before the announcement ended, so it was left as it is. Derived.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $destination,
        public string $name,
        #[Derived] public PinState $state,
        #[Derived] public ?PinWait $waitingFor,
        #[Derived] public ?string $failureReason,
        #[Derived] public bool $changedInBetween,
    ) {}
}
