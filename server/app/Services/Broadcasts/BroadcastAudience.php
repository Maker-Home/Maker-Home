<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\Notifications\TextConsents;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Models\Broadcasts\Broadcast;
use App\Services\MailingLists\MailingListRecipients;
use App\Support\Broadcasts\BroadcastRecipient;
use App\Support\MailingLists\ListRecipient;

/**
 * Who a broadcast goes to now (docs/design.md MSG-4, MSG-5, MSG-9, D102, D206): the one decider of it, for the
 * start of a send and for a preview's counts alike, and never kept but for the one send it starts.
 *
 * By email, each address the broadcast's lists give now, once, as {@see MailingListRecipients} answers: no
 * address unsubscribed from a list or from every list, and none on the do-not-send list. By text, each of
 * the lists' people who may be texted now, at the one number they may be texted at ({@see TextConsents}):
 * a confirmed number of a person who agreed to texts under the wording in force, each number once. To a
 * chat channel, one post to each destination chosen.
 */
final readonly class BroadcastAudience
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcast's lists and destinations.
     * @param  MailingListRecipients  $lists  Who the lists give.
     * @param  TextConsents  $texts  Who may be texted, and at which number.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private MailingListRecipients $lists,
        private TextConsents $texts,
    ) {}

    /**
     * The recipients of the broadcast on each channel it goes by.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return list<BroadcastRecipient>
     */
    public function recipients(Broadcast $broadcast): array
    {
        $recipients = [];
        foreach ($broadcast->channels() as $channel) {
            array_push($recipients, ...$this->on($broadcast, $channel));
        }

        return $recipients;
    }

    /**
     * How many the broadcast goes to now on each of some channels.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  list<BroadcastChannel>  $channels  The channels.
     * @return array<string, int> By channel.
     */
    public function counts(Broadcast $broadcast, array $channels): array
    {
        $counts = [];
        foreach ($channels as $channel) {
            $counts[$channel->value] = count($this->on($broadcast, $channel));
        }

        return $counts;
    }

    /**
     * The recipients on one channel.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  BroadcastChannel  $channel  The channel.
     * @return list<BroadcastRecipient>
     */
    private function on(Broadcast $broadcast, BroadcastChannel $channel): array
    {
        if ($channel === BroadcastChannel::ChatChannel) {
            return array_map(static fn (array $destination): BroadcastRecipient => BroadcastRecipient::destination($destination['pluginRecordId'], $destination['destination']->destination), $this->broadcasts->placesOf($broadcast));
        }
        $lists = $this->broadcasts->listsOf($broadcast);
        if ($channel === BroadcastChannel::Email) {
            return array_map(static fn (ListRecipient $recipient): BroadcastRecipient => new BroadcastRecipient(BroadcastChannel::Email, $recipient->address, $recipient->person?->id, null), $this->lists->of($lists));
        }
        $byNumber = [];
        foreach ($this->lists->peopleOf($lists) as $person) {
            $number = $this->texts->findNumber($person);
            if ($number !== null) {
                $byNumber[$number] ??= new BroadcastRecipient(BroadcastChannel::Text, $number, $person->id, null);
            }
        }

        return array_values($byNumber);
    }
}
