<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Contracts\Notifications\TextConsents;
use App\Enums\Blasts\BlastChannel;
use App\Models\Blasts\Blast;
use App\Services\MailingLists\MailingListRecipients;
use App\Support\Blasts\BlastRecipient;
use App\Support\MailingLists\ListRecipient;

/**
 * Who a blast goes to now (docs/design.md MSG-4, MSG-5, MSG-9, D102, D206): the one decider of it, for the
 * start of a send and for a preview's counts alike, and never kept but for the one send it starts.
 *
 * By email, each address the blast's lists give now, once, as {@see MailingListRecipients} answers: no
 * address unsubscribed from a list or from every list, and none on the do-not-send list. By text, each of
 * the lists' people who may be texted now, at the one number they may be texted at ({@see TextConsents}):
 * a confirmed number of a person who agreed to texts under the wording in force, each number once. To a
 * chat channel, one post to each shared place chosen.
 */
final readonly class BlastAudience
{
    /**
     * @param  BlastBook  $blasts  The blast's lists and places.
     * @param  MailingListRecipients  $lists  Who the lists give.
     * @param  TextConsents  $texts  Who may be texted, and at which number.
     */
    public function __construct(
        private BlastBook $blasts,
        private MailingListRecipients $lists,
        private TextConsents $texts,
    ) {}

    /**
     * The recipients of the blast on each channel it goes by.
     *
     * @param  Blast  $blast  The blast.
     * @return list<BlastRecipient>
     */
    public function recipients(Blast $blast): array
    {
        $recipients = [];
        foreach ($blast->channels() as $channel) {
            array_push($recipients, ...$this->on($blast, $channel));
        }

        return $recipients;
    }

    /**
     * How many the blast goes to now on each of some channels.
     *
     * @param  Blast  $blast  The blast.
     * @param  list<BlastChannel>  $channels  The channels.
     * @return array<string, int> By channel.
     */
    public function counts(Blast $blast, array $channels): array
    {
        $counts = [];
        foreach ($channels as $channel) {
            $counts[$channel->value] = count($this->on($blast, $channel));
        }

        return $counts;
    }

    /**
     * The recipients on one channel.
     *
     * @param  Blast  $blast  The blast.
     * @param  BlastChannel  $channel  The channel.
     * @return list<BlastRecipient>
     */
    private function on(Blast $blast, BlastChannel $channel): array
    {
        if ($channel === BlastChannel::ChatChannel) {
            return array_map(static fn (array $place): BlastRecipient => BlastRecipient::place($place['pluginRecordId'], $place['place']->place), $this->blasts->placesOf($blast));
        }
        $lists = $this->blasts->listsOf($blast);
        if ($channel === BlastChannel::Email) {
            return array_map(static fn (ListRecipient $recipient): BlastRecipient => new BlastRecipient(BlastChannel::Email, $recipient->address, $recipient->person?->id, null), $this->lists->of($lists));
        }
        $byNumber = [];
        foreach ($this->lists->peopleOf($lists) as $person) {
            $number = $this->texts->numberFor($person);
            if ($number !== null) {
                $byNumber[$number] ??= new BlastRecipient(BlastChannel::Text, $number, $person->id, null);
            }
        }

        return array_values($byNumber);
    }
}
