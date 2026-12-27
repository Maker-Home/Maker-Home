<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Channel;
use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationPreference;

/**
 * A person's notifications folded into the groups the server names (NTF-3, POR-9), and what one
 * press on a group writes.
 *
 * A group's switch stands for its notifications that may be turned off: on where all are, off where none is,
 * mixed otherwise. A channel's box stands for the notifications that are on and may go that way and another:
 * one that goes one way alone always goes that way, so a group's choice never moves it. A press writes, for
 * each notification of the group whose choice it changes: nothing for one that goes one way alone and must
 * reach the person; none for one that may be turned off under a switch turned off; and otherwise the channels
 * it goes on now that are not cleared, in the person's order, then those newly ticked that it may use, in its
 * own order. A notification just switched on starts from its own channels. A group whose every notification goes
 * by every way the person has and none can be turned off is fixed, as the server's preferences say and never by its
 * name, and a press on it writes nothing. Text is written only for a person
 * who may be texted. A notification that must reach the person and would be left with none keeps its first
 * channel, which a locked box already prevents. A box left mixed, or drawn disabled for want of consent,
 * changes nothing.
 */
final class NoticeGroups
{
    /** Every one is on, or ticked. */
    public const string ON = 'on';

    /** None is on, or ticked. */
    public const string OFF = 'off';

    /** Some are and some are not. */
    public const string MIXED = 'mixed';

    /** A box that changes nothing: left mixed, or drawn disabled. */
    public const string KEEP = 'keep';

    /** The groups in the order the page draws them. */
    private const array ORDER = [NotificationGroup::Billing, NotificationGroup::MembershipAndAccount, NotificationGroup::ClassesAndEvents, NotificationGroup::Teaching, NotificationGroup::Security];

    /** The channels a group draws, in their order. */
    private const array CHANNELS = [Channel::Email, Channel::ChatDirectMessage, Channel::Text];

    /**
     * The person's notifications in their groups, in the page's order; a group with none is left out, and so is
     * a notification of a group this frontend does not know.
     *
     * @param  list<NotificationPreference>  $preferences  The person's choices, as their list gives them.
     * @return list<NoticeGroup>
     */
    public static function fold(array $preferences): array
    {
        $groups = [];
        foreach (self::ORDER as $group) {
            $in = array_values(array_filter($preferences, static fn (NotificationPreference $preference): bool => self::groupOf($preference) === $group));
            if ($in !== []) {
                $groups[] = self::group($group, $in);
            }
        }

        return $groups;
    }

    /**
     * The group of one name; null where the person has none of it.
     *
     * @param  list<NoticeGroup>  $groups
     * @param  NotificationGroup  $group  The name.
     */
    public static function find(array $groups, NotificationGroup $group): ?NoticeGroup
    {
        foreach ($groups as $one) {
            if ($one->group === $group) {
                return $one;
            }
        }

        return null;
    }

    /**
     * What a press on a group writes: each notification whose choice it changes, with the channels it is to go
     * on, in their order; none where it is to be off.
     *
     * @param  NoticeGroup  $group  The group, as the person's choices stand now.
     * @param  ?bool  $switchOn  Whether its switch is to be on; null where it changes nothing.
     * @param  array<string, string>  $boxes  Each channel's value with {@see ON}, {@see OFF} or {@see KEEP}; a channel left out is kept.
     * @param  bool  $textable  Whether the person may be texted now.
     * @return list<array{0: NotificationPreference, 1: list<Channel>}>
     */
    public static function changes(NoticeGroup $group, ?bool $switchOn, array $boxes, bool $textable): array
    {
        $to = static fn (Channel $channel): string => $boxes[$channel->value] ?? self::KEEP;
        $usable = static fn (Channel $channel): bool => $channel !== Channel::Text || $textable;
        $changes = [];
        foreach ($group->fixed ? [] : $group->preferences as $preference) {
            $own = self::channelsOf($preference->channels);
            if (! $preference->canBeTurnedOff && count($own) === 1) {
                continue;
            }
            $wanted = $preference->canBeTurnedOff && $switchOn !== null ? $switchOn : $preference->wanted;
            $target = [];
            if ($wanted) {
                $from = $preference->wanted ? self::channelsOf($preference->chosenChannels) : $own;
                $target = array_values(array_filter($from, static fn (Channel $channel): bool => $to($channel) !== self::OFF && $usable($channel)));
                foreach ($own as $channel) {
                    if ($to($channel) === self::ON && $usable($channel) && ! in_array($channel, $target, true)) {
                        $target[] = $channel;
                    }
                }
                if ($target === []) {
                    $first = array_values(array_filter($own, $usable))[0] ?? null;
                    $target = $first === null ? [] : [$first];
                }
            }
            $now = $preference->wanted ? self::channelsOf($preference->chosenChannels) : [];
            if ($target !== $now) {
                $changes[] = [$preference, $target];
            }
        }

        return $changes;
    }

    /**
     * One group, with its switch and its channels.
     *
     * @param  NotificationGroup  $name  The group.
     * @param  list<NotificationPreference>  $preferences  Its notifications.
     */
    private static function group(NotificationGroup $name, array $preferences): NoticeGroup
    {
        $switchable = array_values(array_filter($preferences, static fn (NotificationPreference $preference): bool => $preference->canBeTurnedOff));
        $on = count(array_filter($switchable, static fn (NotificationPreference $preference): bool => $preference->wanted));
        $states = [];
        $alone = [];
        foreach (self::CHANNELS as $channel) {
            $using = array_values(array_filter($preferences, static fn (NotificationPreference $preference): bool => in_array($channel, self::channelsOf($preference->channels), true)));
            if ($using === []) {
                continue;
            }
            $alone[$channel->value] = count(array_filter($using, static fn (NotificationPreference $preference): bool => count(self::channelsOf($preference->channels)) === 1));
            $live = array_values(array_filter($using, static fn (NotificationPreference $preference): bool => $preference->wanted));
            $judged = array_values(array_filter($live, static fn (NotificationPreference $preference): bool => count(self::channelsOf($preference->channels)) > 1)) ?: $live;
            $with = count(array_filter($judged, static fn (NotificationPreference $preference): bool => in_array($channel, self::channelsOf($preference->chosenChannels), true)));
            $states[$channel->value] = $judged !== [] && $with === count($judged) ? self::ON : ($with === 0 ? self::OFF : self::MIXED);
        }
        $channels = [];
        foreach (self::CHANNELS as $channel) {
            if (isset($states[$channel->value])) {
                $channels[] = new NoticeGroupChannel($channel, $states[$channel->value], self::locks($channel, $states, $preferences), $alone[$channel->value] ?? 0);
            }
        }

        return new NoticeGroup(
            $name,
            $preferences,
            $switchable === [] ? null : ($on === count($switchable) ? self::ON : ($on === 0 ? self::OFF : self::MIXED)),
            count($switchable),
            $on,
            $channels,
            count(array_filter($preferences, static fn (NotificationPreference $preference): bool => $preference->everywhere)),
            array_filter($preferences, static fn (NotificationPreference $preference): bool => ! $preference->everywhere || $preference->canBeTurnedOff) === [],
        );
    }

    /**
     * Whether clearing a ticked channel would leave a notification that must reach the person, and may go
     * another way, with no other channel: none of its own still ticked, and none it goes on now left mixed.
     *
     * @param  array<string, string>  $states  Each channel's state.
     * @param  list<NotificationPreference>  $preferences  The group's notifications.
     */
    private static function locks(Channel $channel, array $states, array $preferences): bool
    {
        if (($states[$channel->value] ?? self::OFF) !== self::ON) {
            return false;
        }
        foreach ($preferences as $preference) {
            if ($preference->canBeTurnedOff || count(self::channelsOf($preference->channels)) < 2 || ! in_array($channel, self::channelsOf($preference->channels), true)) {
                continue;
            }
            $chosen = self::channelsOf($preference->chosenChannels);
            $left = array_filter(self::channelsOf($preference->channels), static fn (Channel $other): bool => $other !== $channel
                && (($states[$other->value] ?? self::OFF) === self::ON || (($states[$other->value] ?? self::OFF) === self::MIXED && in_array($other, $chosen, true))));
            if ($left === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The group a choice is in; null for one this frontend does not know.
     *
     * @param  NotificationPreference  $preference  The choice.
     */
    private static function groupOf(NotificationPreference $preference): ?NotificationGroup
    {
        return $preference->group instanceof NotificationGroup ? $preference->group : NotificationGroup::tryFrom($preference->group);
    }

    /**
     * The channels this frontend knows of a list, in its order.
     *
     * @param  list<Channel|string>  $channels
     * @return list<Channel>
     */
    private static function channelsOf(array $channels): array
    {
        return array_values(array_filter($channels, static fn (Channel|string $channel): bool => $channel instanceof Channel));
    }
}
