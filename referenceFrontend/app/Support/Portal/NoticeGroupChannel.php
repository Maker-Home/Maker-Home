<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Channel;

/**
 * One channel of a group of notifications as the person's choices stand (docs/design.md NTF-3, POR-9): ticked
 * where every notification of the group that may go that way and is on goes that way, clear where none does,
 * and mixed where they disagree; a notification that goes one way alone is left out of that count, since a
 * group's choice never moves it. Locked where clearing it would leave a notification that must reach the
 * person, and may go another way, with none ticked.
 */
final readonly class NoticeGroupChannel
{
    /**
     * @param  Channel  $channel  The channel.
     * @param  string  $state  {@see NoticeGroups::ON}, {@see NoticeGroups::OFF} or {@see NoticeGroups::MIXED}.
     * @param  bool  $locked  Whether clearing it would leave a notification that must reach the person with no channel.
     * @param  int  $alone  How many of the group's notifications go this way alone.
     */
    public function __construct(
        public Channel $channel,
        public string $state,
        public bool $locked,
        public int $alone,
    ) {}
}
