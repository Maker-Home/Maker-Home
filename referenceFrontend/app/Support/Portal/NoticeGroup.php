<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationPreference;

/**
 * One group of a person's notifications as the Notifications page draws it (NTF-3, POR-9): its
 * notifications in key order, the one switch of those the person may turn off, where it has any, and its
 * channels, each with its state ({@see NoticeGroups}); or, for a group the person chooses nothing for, none
 * of these is drawn.
 */
final readonly class NoticeGroup
{
    /**
     * @param  NotificationGroup  $group  The group, as the server names it.
     * @param  list<NotificationPreference>  $preferences  Its notifications with the person's choice of each, in key order.
     * @param  ?string  $switch  The state of its notifications that may be turned off, {@see NoticeGroups::ON}, {@see NoticeGroups::OFF} or {@see NoticeGroups::MIXED}; null where it has none.
     * @param  int  $switchable  How many of its notifications may be turned off.
     * @param  int  $switchedOn  How many of those are on.
     * @param  list<NoticeGroupChannel>  $channels  Each channel its notifications may go on, in the order email, chat, text.
     * @param  int  $everywhere  How many of its notifications go by every way the person has, whatever is chosen.
     * @param  bool  $fixed  Whether the person chooses nothing for it: every one of its notifications goes by every
     *                       way they have and none can be turned off (NTF-3, NTF-9).
     */
    public function __construct(
        public NotificationGroup $group,
        public array $preferences,
        public ?string $switch,
        public int $switchable,
        public int $switchedOn,
        public array $channels,
        public int $everywhere,
        public bool $fixed,
    ) {}

    /**
     * The id its card's elements are named from on the page.
     */
    public function part(): string
    {
        return 'noticeGroup'.ucfirst($this->group->value);
    }

    /**
     * The name of its form on the page, under which a refusal of its press is drawn.
     */
    public function form(): string
    {
        return 'noticeGroup-'.$this->group->value;
    }

    /**
     * One of its channels; null where none of its notifications goes that way.
     *
     * @param  string  $value  The channel's value.
     */
    public function channel(string $value): ?NoticeGroupChannel
    {
        foreach ($this->channels as $channel) {
            if ($channel->channel->value === $value) {
                return $channel;
            }
        }

        return null;
    }
}
