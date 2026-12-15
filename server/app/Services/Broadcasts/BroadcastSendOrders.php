<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\Authorizer;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Models\Broadcasts\Broadcast;
use App\Services\Notifications\MessageTransports;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\Destination;
use App\Support\Notifications\TransportDestination;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Ordering a broadcast's send, now or at a set time, and moving it until it starts (docs/design.md MSG-4, MSG-5,
 * MSG-7, R185): the one judge of whether a broadcast can be sent.
 *
 * A broadcast is sent only where it goes to at least one list and by at least one channel, each channel has the
 * version it carries and a post has a destination to go to, and the time has not passed; where none of its lists
 * is still kept in the system the import brings it from; where an email can end with the organization's
 * postal address and link to the page that manages subscriptions; and where a transport in use carries
 * each of its channels now. Who may send to its lists is the permission function's: asked of the broadcast
 * the path named before this is reached, and asked again here of the broadcast locked, which is what is sent.
 */
final readonly class BroadcastSendOrders
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcast, its lists and its destinations.
     * @param  BroadcastWords  $words  The settings an email needs.
     * @param  MessageTransports  $transports  Whether a transport carries each channel now.
     * @param  ClockInterface  $clock  The time now.
     * @param  Authorizer  $permissions  Whether the caller may send to the broadcast as it stands locked.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastWords $words,
        private MessageTransports $transports,
        private ClockInterface $clock,
        private Authorizer $permissions,
    ) {}

    /**
     * Order the send, or move it. Every check, the caller's permission to send to the broadcast's lists among
     * them, is made of the broadcast as it stands under its lock, so a change made beside the send is judged
     * with it and never slips past what was judged.
     *
     * @param  Broadcast  $broadcast  The broadcast the path named.
     * @param  ?CarbonImmutable  $sendAt  When it is to start; null for now.
     * @param  Caller  $caller  Who orders it, asked again of the broadcast locked.
     * @param  ActedBy  $orderedBy  Who orders it: a person, or an integration key.
     * @return Broadcast|Refusal The broadcast; a refusal with code `alreadySent` once its send started;
     *                           `permissionMissing` where the caller may not send to what the broadcast now goes
     *                           to; `invalidArgument` for a broadcast with no list or no channel, a channel without its
     *                           version, a post with no destination, or a time that has passed; `inChargeElsewhere`
     *                           for a list the import source is still in charge of; `settingsNeeded` naming each
     *                           setting of the system an email needs that is empty; `channelUnsupported` for a
     *                           channel no transport in use carries now.
     */
    public function order(Broadcast $broadcast, ?CarbonImmutable $sendAt, Caller $caller, ActedBy $orderedBy): Broadcast|Refusal
    {
        return $this->ordered($broadcast, $sendAt, $orderedBy, function (Broadcast $locked) use ($caller): ?Refusal {
            $allowed = $this->permissions->checkRecord($caller, Permission::MessagesBroadcastSend, $locked);

            return $allowed instanceof Refusal ? $allowed : null;
        });
    }

    /**
     * Order the send now of a broadcast an operation of another part made, whose own permission decides who
     * may send it: a message to the people registered for a session (EVT-11). Every other check is made as
     * {@see order()} makes it, of the broadcast as it stands under its lock.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  ActedBy  $orderedBy  Who orders it: a person, or an integration key.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the caller may not send the broadcast, given locked; null where they may.
     * @return Broadcast|Refusal The broadcast; a refusal as {@see order()} answers, or what `$allowed` answered.
     */
    public function orderNow(Broadcast $broadcast, ActedBy $orderedBy, \Closure $allowed): Broadcast|Refusal
    {
        return $this->ordered($broadcast, null, $orderedBy, $allowed);
    }

    /**
     * Order the send at a set time of a broadcast an operation of another part made, whose own permission
     * decides who may send it: an announcement's broadcast, sent at its start (MSG-12). Every other check is
     * made as {@see order()} makes it, of the broadcast as it stands under its lock.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  CarbonImmutable  $sendAt  When it is to start.
     * @param  ActedBy  $orderedBy  Who orders it: a person, or an integration key.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the caller may not send the broadcast, given locked; null where they may.
     * @return Broadcast|Refusal The broadcast; a refusal as {@see order()} answers, or what `$allowed` answered.
     */
    public function orderAt(Broadcast $broadcast, CarbonImmutable $sendAt, ActedBy $orderedBy, \Closure $allowed): Broadcast|Refusal
    {
        return $this->ordered($broadcast, $sendAt, $orderedBy, $allowed);
    }

    /**
     * Order the send, or move it, once the caller is allowed it.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  ?CarbonImmutable  $sendAt  When it is to start; null for now.
     * @param  ActedBy  $orderedBy  Who orders it.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the caller may not send the broadcast, given locked; null where they may.
     * @return Broadcast|Refusal The broadcast, or a refusal as {@see order()} answers.
     */
    private function ordered(Broadcast $broadcast, ?CarbonImmutable $sendAt, ActedBy $orderedBy, \Closure $allowed): Broadcast|Refusal
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();

        return $this->broadcasts->orderSend($broadcast, $sendAt ?? $now, $orderedBy, function (Broadcast $locked) use ($sendAt, $now, $allowed): ?Refusal {
            return $allowed($locked) ?? $this->judge($locked, $sendAt, $now);
        });
    }

    /**
     * Why a broadcast is not to be sent as it stands; null where nothing stops it.
     *
     * @param  Broadcast  $broadcast  The broadcast, locked.
     * @param  ?CarbonImmutable  $sendAt  When it is to start; null for now.
     * @param  CarbonImmutable  $now  The time now.
     */
    private function judge(Broadcast $broadcast, ?CarbonImmutable $sendAt, CarbonImmutable $now): ?Refusal
    {
        $status = $broadcast->status();
        if (! in_array($status, [BroadcastStatus::Draft, BroadcastStatus::Scheduled], true)) {
            return BroadcastRepository::alreadySent();
        }
        $lists = $this->broadcasts->listsOf($broadcast);
        $destinations = $this->broadcasts->placesOf($broadcast);
        $problems = [];
        if ($lists === []) {
            $problems['lists'] = 'A broadcast goes to at least one mailing list.';
        }
        $channels = $broadcast->channels();
        if ($channels === []) {
            $problems['channels'] = 'A broadcast goes by at least one channel.';
        }
        if (in_array(BroadcastChannel::Email, $channels, true) && ($broadcast->subject === null || $broadcast->body === null)) {
            $problems['longVersion'] = 'An email carries the long version: write it first.';
        }
        if ((in_array(BroadcastChannel::Text, $channels, true) || in_array(BroadcastChannel::ChatChannel, $channels, true)) && $broadcast->short_body === null) {
            $problems['shortVersion'] = 'A text and a post carry the short version: write it first.';
        }
        if (in_array(BroadcastChannel::ChatChannel, $channels, true) && $destinations === []) {
            $problems['destinations'] = 'A post goes to at least one destination.';
        }
        if ($sendAt !== null && $sendAt->lessThan($now)) {
            $problems['sendAt'] = 'This time has passed.';
        }
        if ($problems !== []) {
            return StandardRefusals::invalidArgument($problems, 'The broadcast cannot be sent as it is; fields names what is missing.');
        }
        foreach ($lists as $list) {
            if ($list->in_charge === MailingListCharge::Source) {
                return new Refusal(RefusalCode::InChargeElsewhere, "The list {$list->name} is still kept in the system the import brings it from, so nothing is sent to it from here until an admin takes it into this system's charge.", 'A mailing list of the broadcast is in the import source\'s charge.');
            }
        }
        if (in_array(BroadcastChannel::Email, $channels, true)) {
            $needed = $this->words->settingsNeeded();
            if ($needed !== []) {
                return new Refusal(RefusalCode::SettingsNeeded, 'An email to a mailing list needs settings that are not set yet. Set them first.', 'A setting of the system an email of a broadcast needs is empty; fields names each.', $needed);
            }
        }
        foreach ($channels as $channel) {
            if (! $this->carried($channel, $destinations)) {
                return new Refusal(RefusalCode::ChannelUnsupported, 'No message transport in use can send this broadcast '.self::by($channel).' now.', 'No message transport in use carries the channel '.$channel->value.'.', ['channels' => 'Nothing carries '.$channel->value.' now.']);
            }
        }

        return null;
    }

    /**
     * Whether a transport in use carries a channel now, to every destination for a post.
     *
     * @param  BroadcastChannel  $channel  The channel.
     * @param  list<array{destination: TransportDestination, pluginRecordId: int}>  $destinations  The broadcast's destinations.
     */
    private function carried(BroadcastChannel $channel, array $destinations): bool
    {
        if ($channel !== BroadcastChannel::ChatChannel) {
            return $this->transports->for($channel->channel(), new Destination(null, null, null)) !== null;
        }
        foreach ($destinations as $destination) {
            if ($this->transports->for($channel->channel(), new Destination(null, $destination['destination']->destination, $destination['pluginRecordId'])) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * How a channel is named in a sentence.
     *
     * @param  BroadcastChannel  $channel  The channel.
     */
    private static function by(BroadcastChannel $channel): string
    {
        return match ($channel) {
            BroadcastChannel::Email => 'by email',
            BroadcastChannel::Text => 'by text',
            BroadcastChannel::ChatChannel => 'to its chat channels',
        };
    }
}
