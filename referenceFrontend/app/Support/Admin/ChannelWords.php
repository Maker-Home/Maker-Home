<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AutomaticChannel;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\PeopleSetKey;

/**
 * What the Channels screen says (docs/design.md SLK-4): the people an automatic channel follows, whether
 * it removes people, its status, and the sentences of the page and its form. Every word about a channel is
 * worked out from what the API answered, and decides nothing.
 */
final readonly class ChannelWords
{
    /** The page's title. */
    public const string TITLE = 'Channels';

    /** The line under the title. */
    public const string LINE = 'Chat channels that add and remove people by themselves.';

    /** The list with no channel. */
    public const string EMPTY = 'No automatic channels yet.';

    /** The form's title. */
    public const string ADD = 'Add a channel';

    /** The line under the form's fields. */
    public const string WITHIN = 'People are added within ten minutes. People who no longer qualify are removed and told.';

    /** What "A new channel" says where it cannot be chosen. */
    public const string CHOOSE_EXISTING = 'Choose an existing channel.';

    /** The done line of an add. */
    public const string ADDED = 'The channel is automatic now.';

    /** The done line of a delete. */
    public const string DELETED = 'The channel is no longer automatic.';

    /** The question of the confirm that deletes one. */
    public const string DELETE_TITLE = 'Delete this automatic channel?';

    /** What deleting one keeps and stops. */
    public const string DELETE_SAYS = 'The channel and the people in it stay. Nobody is added or removed any more.';

    /** What a set's record that is gone reads. */
    public const string RECORD_GONE = 'No longer on record';

    /**
     * The people a channel follows: the set's words with its record's name, or with a sentence where the
     * record it names is gone. A set the read of the sets does not give is named by its key in words.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gave, by key; empty where it was refused.
     */
    public static function people(AutomaticChannel $channel, array $sets): string
    {
        $chosen = $channel->peopleSet;
        $key = $chosen->set instanceof PeopleSetKey ? $chosen->set->value : $chosen->set;
        $set = $sets[$key] ?? null;
        $words = $set === null ? Words::of($chosen->set) : MailingListWords::set($set);
        if ($chosen->record !== null) {
            return $words.': '.$chosen->record->name;
        }

        return $set !== null && $set->recordType !== null ? $words.': '.self::RECORD_GONE : $words;
    }

    /**
     * Whether a channel removes the people who leave its set, in a word.
     *
     * @param  AutomaticChannel  $channel  The channel.
     */
    public static function removesPeople(AutomaticChannel $channel): string
    {
        return $channel->removesPeople ? 'Yes' : 'No';
    }

    /**
     * A channel's status: OK, or what stopped its last run, as the server wrote it.
     *
     * @param  AutomaticChannel  $channel  The channel.
     */
    public static function status(AutomaticChannel $channel): string
    {
        return $channel->problem ?? 'OK';
    }
}
