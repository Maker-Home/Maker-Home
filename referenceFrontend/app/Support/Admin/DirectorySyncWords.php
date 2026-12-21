<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\DirectorySync;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\RefusalCode;
use App\Support\Api\ShownRefusal;

/**
 * What the Directory sync page, its form and a program's Synced program directory card say (docs/design.md
 * SLK-4, SLK-12): the part of the directory a directory sync follows, its channel by the chat service's
 * own name, whether it removes people, its status, the choice of a program's directory, and the sentences
 * of the page, the form and the card.
 * Every word about a sync is worked out from what the API answered, and decides nothing.
 */
final readonly class DirectorySyncWords
{
    /** The page's title and its menu entry. */
    public const string TITLE = 'Directory sync';

    /** The line under the title. */
    public const string LINE = 'Keeps chat channels in sync with the directory, or a part of it.';

    /** The card and the table of the page. */
    public const string LIST_TITLE = 'Directory syncs';

    /** The list with no directory sync. */
    public const string EMPTY = 'No directory syncs yet.';

    /** The page's button and the form's title. */
    public const string ADD = 'Add a directory sync';

    /** The form's save. */
    public const string SAVE = 'Sync';

    /** Why Add is drawn disabled where no chat plugin that syncs channels is enabled. */
    public const string NO_SERVICE = "You can't add a directory sync until a chat plugin that syncs channels is enabled.";

    /** A row's button and its confirm's button. */
    public const string STOP = 'Stop syncing';

    /** The line under the form's fields. */
    public const string WITHIN = 'People are added within ten minutes. People who leave this part of the directory are removed from the channel and told.';

    /** The line under the fields of a sync that follows the people who completed a program. */
    public const string WITHIN_PROGRAM = 'People who complete a class of this program are added within ten minutes. Nobody is removed.';

    /** The line under the add form's fields where it is fixed to a program. */
    public const string WITHIN_SOON = 'People are added within ten minutes.';

    /** The hint under the choice of a program's completers. */
    public const string PROGRAM_COMPLETERS_HINT = 'Everyone who completes a class of this program is added. Nobody is removed.';

    /** The hint under the choice of the holders of a certification a program grants. */
    public const string PROGRAM_HOLDERS_HINT = 'A holder is added while their certification counts, and removed and told once it does not.';

    /** Why the choice of a certification's holders is drawn disabled where the program grants none. */
    public const string NO_CERTIFICATION = "You can't choose this until the program grants a certification.";

    /** What a person who may not see directory syncs reads in their place. */
    public const string CANNOT_SEE = "You can't see directory syncs.";

    /** What a part's record that is gone reads. */
    public const string RECORD_GONE = 'No longer on record';

    /** The title of a program's card. */
    public const string PROGRAM_TITLE = 'Synced program directory';

    /** The line under the title of a program's card. */
    public const string PROGRAM_LINE = 'A channel follows the people who completed this program, or the holders of a certification it grants.';

    /** A program's card with no sync. */
    public const string PROGRAM_EMPTY = 'Not synced.';

    /** A program's button where several chat services sync channels, or none does. */
    public const string PROGRAM_ADD = 'Sync to a channel';

    /** Last synced, before the first sync. */
    public const string NOT_YET = 'Not yet';

    /** The words of each part of the directory, by the set's key. */
    private const array PARTS = [
        'goodStandingOrGrace' => 'Member directory',
        'goodStanding' => 'Member directory: good standing',
        'onPlan' => 'Plan directory',
        'roleHolders' => 'Role directory',
        'certificationHolders' => 'Certification directory',
        'sessionRegistrants' => 'Event directory',
        'instructors' => 'Instructor directory',
        'completedProgram' => 'Program directory',
    ];

    /** The parts of the directory that name a record, by the set's key. */
    private const array NAMES_RECORD = ['onPlan', 'roleHolders', 'certificationHolders', 'sessionRegistrants', 'completedProgram'];

    /**
     * The refusal of the read of the parts of the directory, as the form's Directory draws it: for a person
     * who may not see them, what they can't see, with the permission that shows them; any other refusal in
     * the API's words.
     *
     * @param  ShownRefusal  $refused  The refusal of `listPeopleSets`.
     */
    public static function partsRefused(ShownRefusal $refused): ShownRefusal
    {
        return $refused->knownCode() === RefusalCode::PermissionMissing
            ? new ShownRefusal($refused->code, "You do not have permission to see the parts of the directory, so you can't choose one.", [], $refused->permission)
            : $refused;
    }

    /**
     * A part of the directory without its record, as the form's radios name it: the words of a set the
     * frontend knows, or the API's words for one it does not, capitalized.
     *
     * @param  PeopleSetKey|string  $key  The set's key.
     * @param  ?MailingListPeopleSet  $set  The set as listPeopleSets gave it; null where it did not.
     */
    public static function part(PeopleSetKey|string $key, ?MailingListPeopleSet $set): string
    {
        $value = $key instanceof PeopleSetKey ? $key->value : $key;

        return self::PARTS[$value] ?? ($set === null ? Words::of($value) : MailingListWords::set($set));
    }

    /**
     * The part of the directory a form opened fixed to one follows, as one line: "Program directory:
     * Laser cutting", or the part's words alone where it names no record.
     *
     * @param  MailingListPeopleSet  $set  The set, as listPeopleSets gave it.
     * @param  ?string  $recordName  The name of the record it names, as the form's choices give it; null for none.
     */
    public static function fixedPart(MailingListPeopleSet $set, ?string $recordName): string
    {
        $words = self::part($set->set, $set);

        return $recordName === null ? $words : $words.': '.$recordName;
    }

    /**
     * The part of the directory a sync follows: the part's words with its record's name, or with "No
     * longer on record" where the record it names is gone.
     *
     * @param  DirectorySync  $sync  The directory sync.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gave, by key; empty where it was refused.
     */
    public static function directory(DirectorySync $sync, array $sets): string
    {
        $chosen = $sync->peopleSet;
        $key = $chosen->set instanceof PeopleSetKey ? $chosen->set->value : $chosen->set;
        $set = $sets[$key] ?? null;
        $words = self::part($key, $set);
        if ($chosen->record !== null) {
            return $words.': '.$chosen->record->name;
        }

        return in_array($key, self::NAMES_RECORD, true) || $set?->recordType !== null ? $words.': '.self::RECORD_GONE : $words;
    }

    /**
     * A sync's channel, named with its chat service, as "{chat service}: {channel}".
     *
     * @param  DirectorySync  $sync  The directory sync.
     */
    public static function channel(DirectorySync $sync): string
    {
        return $sync->plugin->name.': '.$sync->channelName;
    }

    /**
     * Whether a sync removes the people who leave its part of the directory, in a word.
     *
     * @param  DirectorySync  $sync  The directory sync.
     */
    public static function removesPeople(DirectorySync $sync): string
    {
        return $sync->removesPeople ? 'Yes' : 'No';
    }

    /**
     * A sync's status: OK, or what stopped its last sync, as the server worded it.
     *
     * @param  DirectorySync  $sync  The directory sync.
     */
    public static function status(DirectorySync $sync): string
    {
        return $sync->problem ?? 'OK';
    }

    /**
     * The title of the confirm that stops a sync.
     *
     * @param  DirectorySync  $sync  The directory sync.
     */
    public static function stopTitle(DirectorySync $sync): string
    {
        return 'Stop syncing '.$sync->channelName.'?';
    }

    /**
     * What stopping a sync keeps and stops.
     *
     * @param  DirectorySync  $sync  The directory sync.
     */
    public static function stopSays(DirectorySync $sync): string
    {
        return 'The '.$sync->plugin->name.' channel and everyone in it stay. Nobody is added or removed any more.';
    }

    /**
     * The done line of a stop.
     *
     * @param  string  $channelName  The channel's name, as the confirm sent it; blank where it sent none.
     */
    public static function stopped(string $channelName): string
    {
        return $channelName === '' ? 'Stopped syncing.' : 'Stopped syncing '.$channelName.'.';
    }

    /**
     * The done line of an add.
     *
     * @param  DirectorySync  $sync  The directory sync made.
     */
    public static function added(DirectorySync $sync): string
    {
        return $sync->plugin->name.' channel '.$sync->channelName.' is now synced.';
    }

    /**
     * The button of a program's card: "Sync to {chat service}" where one chat service syncs channels, "Sync
     * to a channel" where several do, or none.
     *
     * @param  list<DirectorySyncTransport>  $services  The chat services that sync channels.
     */
    public static function programAdd(array $services): string
    {
        return count($services) === 1 ? 'Sync to '.$services[0]->name : self::PROGRAM_ADD;
    }
}
