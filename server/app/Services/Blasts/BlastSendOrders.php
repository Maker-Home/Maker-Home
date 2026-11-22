<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Contracts\PermissionAnswer;
use App\Enums\Blasts\BlastChannel;
use App\Enums\Blasts\BlastStatus;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Models\Blasts\Blast;
use App\Services\Notifications\MessageTransports;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\Destination;
use App\Support\Notifications\SharedPlace;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Ordering a blast's send, now or at a set time, and moving it until it starts (docs/design.md MSG-4, MSG-5,
 * MSG-7, R185): the one judge of whether a blast can be sent.
 *
 * A blast is sent only where it goes to at least one list and by at least one channel, each channel has the
 * version it carries and a post has a place to go to, and the time has not passed; where none of its lists
 * is still kept in the system the import brings it from; where an email can end with the organization's
 * postal address and link to the page that manages subscriptions; and where a transport in use carries
 * each of its channels now. Who may send to its lists is the permission function's: asked of the blast
 * the path named before this is reached, and asked again here of the blast locked, which is what is sent.
 */
final readonly class BlastSendOrders
{
    /**
     * @param  BlastBook  $blasts  The blast, its lists and its places.
     * @param  BlastWords  $words  The settings an email needs.
     * @param  MessageTransports  $transports  Whether a transport carries each channel now.
     * @param  ClockInterface  $clock  The time now.
     * @param  PermissionAnswer  $permissions  Whether the caller may send to the blast as it stands locked.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastWords $words,
        private MessageTransports $transports,
        private ClockInterface $clock,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Order the send, or move it. Every check, the caller's permission to send to the blast's lists among
     * them, is made of the blast as it stands under its lock, so a change made beside the send is judged
     * with it and never slips past what was judged.
     *
     * @param  Blast  $blast  The blast the path named.
     * @param  ?CarbonImmutable  $sendAt  When it is to start; null for now.
     * @param  Caller  $caller  Who orders it, asked again of the blast locked.
     * @param  ActedBy  $orderedBy  Who orders it: a person, or an integration key.
     * @return Blast|Refusal The blast; a refusal with code `alreadySent` once its send started;
     *                       `permissionMissing` where the caller may not send to what the blast now goes
     *                       to; `malformed` for a blast with no list or no channel, a channel without its
     *                       version, a post with no place, or a time that has passed; `inChargeElsewhere`
     *                       for a list the import source is still in charge of; `settingsNeeded` naming each
     *                       setting of the system an email needs that is empty; `noWorkingChannel` for a
     *                       channel no transport in use carries now.
     */
    public function order(Blast $blast, ?CarbonImmutable $sendAt, Caller $caller, ActedBy $orderedBy): Blast|Refusal
    {
        return $this->ordered($blast, $sendAt, $orderedBy, function (Blast $locked) use ($caller): ?Refusal {
            $allowed = $this->permissions->forRecord($caller, Permission::MessagesBlastSend, $locked);

            return $allowed instanceof Refusal ? $allowed : null;
        });
    }

    /**
     * Order the send now of a blast an operation of another part made, whose own permission decides who
     * may send it: a message to the people registered for an event (EVT-11). Every other check is made as
     * {@see order()} makes it, of the blast as it stands under its lock.
     *
     * @param  Blast  $blast  The blast.
     * @param  ActedBy  $orderedBy  Who orders it: a person, or an integration key.
     * @param  \Closure(Blast): ?Refusal  $allowed  Why the caller may not send the blast, given locked; null where they may.
     * @return Blast|Refusal The blast; a refusal as {@see order()} answers, or what `$allowed` answered.
     */
    public function orderNow(Blast $blast, ActedBy $orderedBy, \Closure $allowed): Blast|Refusal
    {
        return $this->ordered($blast, null, $orderedBy, $allowed);
    }

    /**
     * Order the send at a set time of a blast an operation of another part made, whose own permission
     * decides who may send it: an announcement's blast, sent at its start (MSG-12). Every other check is
     * made as {@see order()} makes it, of the blast as it stands under its lock.
     *
     * @param  Blast  $blast  The blast.
     * @param  CarbonImmutable  $sendAt  When it is to start.
     * @param  ActedBy  $orderedBy  Who orders it: a person, or an integration key.
     * @param  \Closure(Blast): ?Refusal  $allowed  Why the caller may not send the blast, given locked; null where they may.
     * @return Blast|Refusal The blast; a refusal as {@see order()} answers, or what `$allowed` answered.
     */
    public function orderAt(Blast $blast, CarbonImmutable $sendAt, ActedBy $orderedBy, \Closure $allowed): Blast|Refusal
    {
        return $this->ordered($blast, $sendAt, $orderedBy, $allowed);
    }

    /**
     * Order the send, or move it, once the caller is allowed it.
     *
     * @param  Blast  $blast  The blast.
     * @param  ?CarbonImmutable  $sendAt  When it is to start; null for now.
     * @param  ActedBy  $orderedBy  Who orders it.
     * @param  \Closure(Blast): ?Refusal  $allowed  Why the caller may not send the blast, given locked; null where they may.
     * @return Blast|Refusal The blast, or a refusal as {@see order()} answers.
     */
    private function ordered(Blast $blast, ?CarbonImmutable $sendAt, ActedBy $orderedBy, \Closure $allowed): Blast|Refusal
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();

        return $this->blasts->orderSend($blast, $sendAt ?? $now, $orderedBy, function (Blast $locked) use ($sendAt, $now, $allowed): ?Refusal {
            return $allowed($locked) ?? $this->judge($locked, $sendAt, $now);
        });
    }

    /**
     * Why a blast is not to be sent as it stands; null where nothing stops it.
     *
     * @param  Blast  $blast  The blast, locked.
     * @param  ?CarbonImmutable  $sendAt  When it is to start; null for now.
     * @param  CarbonImmutable  $now  The time now.
     */
    private function judge(Blast $blast, ?CarbonImmutable $sendAt, CarbonImmutable $now): ?Refusal
    {
        $status = $blast->status();
        if (! in_array($status, [BlastStatus::Draft, BlastStatus::Scheduled], true)) {
            return BlastBook::alreadySent();
        }
        $lists = $this->blasts->listsOf($blast);
        $places = $this->blasts->placesOf($blast);
        $problems = [];
        if ($lists === []) {
            $problems['lists'] = 'A blast goes to at least one mailing list.';
        }
        $channels = $blast->channels();
        if ($channels === []) {
            $problems['channels'] = 'A blast goes by at least one channel.';
        }
        if (in_array(BlastChannel::Email, $channels, true) && ($blast->subject === null || $blast->body === null)) {
            $problems['longVersion'] = 'An email carries the long version: write it first.';
        }
        if ((in_array(BlastChannel::Text, $channels, true) || in_array(BlastChannel::ChatChannel, $channels, true)) && $blast->short_body === null) {
            $problems['shortVersion'] = 'A text and a post carry the short version: write it first.';
        }
        if (in_array(BlastChannel::ChatChannel, $channels, true) && $places === []) {
            $problems['sharedPlaces'] = 'A post goes to at least one shared place.';
        }
        if ($sendAt !== null && $sendAt->lessThan($now)) {
            $problems['sendAt'] = 'This time has passed.';
        }
        if ($problems !== []) {
            return StandardRefusals::malformed($problems, 'The blast cannot be sent as it is; fields names what is missing.');
        }
        foreach ($lists as $list) {
            if ($list->in_charge === MailingListCharge::Source) {
                return new Refusal(RefusalCode::InChargeElsewhere, "The list {$list->name} is still kept in the system the import brings it from, so nothing is sent to it from here until an admin takes it into this system's charge.", 'A mailing list of the blast is in the import source\'s charge.');
            }
        }
        if (in_array(BlastChannel::Email, $channels, true)) {
            $needed = $this->words->settingsNeeded();
            if ($needed !== []) {
                return new Refusal(RefusalCode::SettingsNeeded, 'An email to a mailing list needs settings that are not set yet. Set them first.', 'A setting of the system an email of a blast needs is empty; fields names each.', $needed);
            }
        }
        foreach ($channels as $channel) {
            if (! $this->carried($channel, $places)) {
                return new Refusal(RefusalCode::NoWorkingChannel, 'No message transport in use can send this blast '.self::by($channel).' now.', 'No message transport in use carries the channel '.$channel->value.'.', ['channels' => 'Nothing carries '.$channel->value.' now.']);
            }
        }

        return null;
    }

    /**
     * Whether a transport in use carries a channel now, to every shared place for a post.
     *
     * @param  BlastChannel  $channel  The channel.
     * @param  list<array{place: SharedPlace, pluginRecordId: int}>  $places  The blast's shared places.
     */
    private function carried(BlastChannel $channel, array $places): bool
    {
        if ($channel !== BlastChannel::ChatChannel) {
            return $this->transports->for($channel->channel(), new Destination(null, null, null)) !== null;
        }
        foreach ($places as $place) {
            if ($this->transports->for($channel->channel(), new Destination(null, $place['place']->place, $place['pluginRecordId'])) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * How a channel is named in a sentence.
     *
     * @param  BlastChannel  $channel  The channel.
     */
    private static function by(BlastChannel $channel): string
    {
        return match ($channel) {
            BlastChannel::Email => 'by email',
            BlastChannel::Text => 'by text',
            BlastChannel::ChatChannel => 'to its chat channels',
        };
    }
}
