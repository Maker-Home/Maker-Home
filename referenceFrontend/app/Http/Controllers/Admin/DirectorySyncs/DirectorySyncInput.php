<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ChangeDirectorySyncRequest;
use App\ApiClient\ChangeDirectorySyncRequestPeopleSet;
use App\ApiClient\ChangeDirectorySyncRequestPeopleSetSet;
use App\ApiClient\CreateDirectorySyncRequest;
use App\ApiClient\CreateDirectorySyncRequestPeopleSet;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecordType;
use App\ApiClient\Reference;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\MailingLists\MailingListInput;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\MailingListWords;
use App\Support\Admin\RefererPage;
use App\Support\Api\ShownRefusal;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the form that adds a directory sync, and the form of a directory sync's page, hold (docs/design.md
 * SLK-4). The form of a directory sync's page holds the part of the directory alone, as the add form asks it
 * ({@see self::toChange()}). The add form holds the chat service, by its plugin's
 * id, chosen among those that sync channels or fixed where there is one; an existing channel of that
 * service, chosen in that service's own select by the chat service's own id for it as listChatChannels
 * gave it ({@see self::channelIdField()}), or a new one by its name, private or not; and the part of the
 * directory it follows, with the record a part of one plan, role, certification, session or program names,
 * chosen in the field of its type as the mailing list form has it. A form that cannot be sent at all
 * (neither type of channel, no chat service, no channel chosen, no part, a part that names a record with
 * none chosen) is answered here as the API answers a malformed field, on that field; the API judges
 * everything else.
 *
 * The form can be opened with its part of the directory fixed, by the set's key and its record's id in
 * the query of its address, as its fields name them ({@see self::fixed()}): a program's page opens it so
 * for the people who completed the program. The fixed part is checked against the sets and records the
 * form would offer, and sent as hidden fields with {@see self::FIXED}, so its refusal opens the form fixed
 * again. Fixed to a program, the form asks which of the program's directories the channel follows
 * ({@see self::programChoices()}): the people who completed it, chosen from the start, or the holders of a
 * certification it grants, sent as {@see self::PROGRAM_DIRECTORY}.
 */
final readonly class DirectorySyncInput
{
    /** The choice of an existing channel or a new one. */
    public const string CHANNEL = 'channel';

    /** The choice of an existing channel. */
    public const string EXISTING = 'existing';

    /** The choice of a new channel. */
    public const string NEW = 'new';

    /** The group of the existing channel chosen, one select for each chat service, and the field a refusal names. */
    public const string PLACE = 'channelId';

    /** The field of a new channel's name, as the operation names it. */
    public const string NAME = 'channelName';

    /** The tick that makes a new channel private, as the operation names it. */
    public const string PRIVATE = 'channelPrivate';

    /** The field of the chat service, by its plugin's id: a radio for each where several sync channels, hidden where one does. */
    public const string PLUGIN = 'pluginId';

    /** The mark of a form sent with its set of people fixed. */
    public const string FIXED = 'fixed';

    /** The choice of a program's directory, on a form fixed to a program: {@see self::COMPLETERS}, or {@see self::HOLDERS} and a certification's id. */
    public const string PROGRAM_DIRECTORY = 'programDirectory';

    /** The choice of the people who completed the program. */
    public const string COMPLETERS = PeopleSetKey::CompletedProgram->value;

    /** The start of the choice of the holders of a certification the program grants, before the certification's id. */
    public const string HOLDERS = PeopleSetKey::CertificationHolders->value;

    /** The longest value of the page's query its form is sent with. */
    private const int LONGEST = 64;

    /**
     * The name of the select of one chat service's channels.
     *
     * @param  string  $pluginId  The chat plugin's id.
     */
    public static function channelIdField(string $pluginId): string
    {
        return self::PLACE.'['.$pluginId.']';
    }

    /**
     * The new directory sync, as createDirectorySync takes it.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the type of record each is chosen with.
     * @return CreateDirectorySyncRequest|ShownRefusal `invalidArgument`, on its field, for a form that cannot be sent.
     */
    public static function toCreate(Request $request, array $sets): CreateDirectorySyncRequest|ShownRefusal
    {
        $type = FormInput::text($request, self::CHANNEL);
        if ($type !== self::EXISTING && $type !== self::NEW) {
            return self::invalidArgument(self::CHANNEL, 'Choose an existing channel or a new one.');
        }
        $chosen = self::chosenSet($request, $sets);
        if ($chosen instanceof ShownRefusal) {
            return $chosen;
        }
        $peopleSet = new CreateDirectorySyncRequestPeopleSet(...$chosen);
        $pluginId = FormInput::filled($request, self::PLUGIN);
        if ($pluginId === null) {
            return self::invalidArgument(self::PLUGIN, 'Choose a chat service.');
        }
        if ($type === self::NEW) {
            return new CreateDirectorySyncRequest($pluginId, $peopleSet, channelName: FormInput::text($request, self::NAME), channelPrivate: FormInput::ticked($request, self::PRIVATE));
        }
        $channelId = FormInput::group($request, self::PLACE)[$pluginId] ?? null;
        if (! is_string($channelId) || $channelId === '') {
            return self::invalidArgument(self::PLACE, 'Choose a channel.');
        }

        return new CreateDirectorySyncRequest($pluginId, $peopleSet, channelId: $channelId);
    }

    /**
     * The changed directory sync, as changeDirectorySync takes it: the part of the directory chosen on its page.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the type of record each is chosen with.
     * @return ChangeDirectorySyncRequest|ShownRefusal `invalidArgument`, on its field, for a form that cannot be sent.
     */
    public static function toChange(Request $request, array $sets): ChangeDirectorySyncRequest|ShownRefusal
    {
        $chosen = self::chosenSet($request, $sets);

        return $chosen instanceof ShownRefusal ? $chosen : new ChangeDirectorySyncRequest(new ChangeDirectorySyncRequestPeopleSet(...$chosen));
    }

    /**
     * The part of the directory a form names, written as one text to compare: the set's key and the id of the
     * record it names, as the form sends them, or as a directory sync's page draws them.
     *
     * @param  string  $set  The set's key.
     * @param  ?string  $recordId  The record's id; null or blank for none.
     */
    public static function written(string $set, ?string $recordId): string
    {
        return json_encode([$set, $recordId ?? ''], JSON_THROW_ON_ERROR);
    }

    /**
     * The part of the directory a form sends, written as {@see written()} writes it: the set chosen and the
     * record in that set's field, blank where the set names none.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key.
     */
    public static function typed(Request $request, array $sets): string
    {
        $key = FormInput::text($request, MailingListInput::SET);
        $recordType = ($sets[$key] ?? null)?->recordType;

        return self::written($key, $recordType instanceof PeopleSetRecordType ? FormInput::text($request, MailingListInput::recordField($recordType)) : null);
    }

    /**
     * The part of the directory a form sends, checked as the API would check it can be sent: a set the sets
     * give, and the record of a set that names one.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key.
     * @return array{0: ChangeDirectorySyncRequestPeopleSetSet, 1: string|Omitted}|ShownRefusal The set and its record, or `invalidArgument` on its field.
     */
    private static function chosenSet(Request $request, array $sets): array|ShownRefusal
    {
        $programDirectory = FormInput::filled($request, self::PROGRAM_DIRECTORY);
        if ($programDirectory !== null) {
            return self::programDirectory($request, $programDirectory, $sets);
        }
        $key = FormInput::text($request, MailingListInput::SET);
        $set = $sets[$key] ?? null;
        $setKey = ChangeDirectorySyncRequestPeopleSetSet::tryFrom($key);
        if ($set === null || $setKey === null) {
            return self::invalidArgument(MailingListInput::SET_FIELD, 'Choose who is in the channel.');
        }
        $recordId = Omitted::Field;
        if ($set->recordType instanceof PeopleSetRecordType) {
            $recordId = FormInput::filled($request, MailingListInput::recordField($set->recordType));
            if ($recordId === null) {
                return self::invalidArgument(MailingListInput::RECORD_FIELD, 'Choose the '.strtolower(MailingListWords::recordLabel($set->recordType)).'.');
            }
        }

        return [$setKey, $recordId];
    }

    /**
     * The part of the directory a form fixed to a program sends as its choice of the program's directory: the
     * people who completed the program in its record's field, or the holders of the certification named
     * after {@see self::HOLDERS}.
     *
     * @param  Request  $request  The form.
     * @param  string  $chosen  The choice sent.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key.
     * @return array{0: ChangeDirectorySyncRequestPeopleSetSet, 1: string}|ShownRefusal The set and its record, or `invalidArgument` on the set's field.
     */
    private static function programDirectory(Request $request, string $chosen, array $sets): array|ShownRefusal
    {
        [$key, $recordId] = explode(':', $chosen, 2) + [1 => ''];
        if ($key === self::COMPLETERS) {
            $recordId = (string) FormInput::filled($request, MailingListInput::recordField(PeopleSetRecordType::Program));
        }
        if (($key !== self::COMPLETERS && $key !== self::HOLDERS) || ! isset($sets[$key]) || preg_match(Ids::REGEX, $recordId) !== 1) {
            return self::invalidArgument(MailingListInput::SET_FIELD, 'Choose who is in the channel.');
        }

        return [ChangeDirectorySyncRequestPeopleSetSet::from($key), $recordId];
    }

    /**
     * The choices of a program's directory on a form fixed to it, in the part's words: the people who completed
     * it, then the holders of each certification it grants; where it grants none, the holders' choice alone,
     * drawn disabled with why.
     *
     * @param  string  $programName  The program's name.
     * @param  list<Reference>  $certifications  The certifications it grants.
     * @return array{choices: array<string, string>, disabled: list<string>, hints: array<string, string>}
     */
    public static function programChoices(string $programName, array $certifications): array
    {
        $choices = [self::COMPLETERS => DirectorySyncWords::part(self::COMPLETERS, null).': '.$programName];
        $hints = [self::COMPLETERS => DirectorySyncWords::PROGRAM_COMPLETERS_HINT];
        if ($certifications === []) {
            return [
                'choices' => [...$choices, self::HOLDERS => DirectorySyncWords::part(self::HOLDERS, null)],
                'disabled' => [self::HOLDERS],
                'hints' => [...$hints, self::HOLDERS => DirectorySyncWords::NO_CERTIFICATION],
            ];
        }
        foreach ($certifications as $certification) {
            $value = self::HOLDERS.':'.$certification->id;
            $choices[$value] = DirectorySyncWords::part(self::HOLDERS, null).': '.$certification->name;
            $hints[$value] = DirectorySyncWords::PROGRAM_HOLDERS_HINT;
        }

        return ['choices' => $choices, 'disabled' => [], 'hints' => $hints];
    }

    /**
     * The part of the directory the form's address fixes, checked against what the form would offer: null where
     * the address fixes none; the set's key, the field and id of its record, and the words the form draws
     * where it is one the sets give and its record is one of that type's choices; otherwise the refusal the
     * form gives a set it does not offer, or the refusal of the read it could not be checked against.
     *
     * @param  Request  $request  The form's request, with the set and its record in the query.
     * @param  array<string, MailingListPeopleSet>|ShownRefusal  $sets  The sets listPeopleSets gives, by key, or the refusal of their read.
     * @param  array<string, array<string, string>|ShownRefusal>  $records  The records each type of record offers, by the type's value.
     * @return array{set: string, field: ?string, recordId: ?string, words: string}|ShownRefusal|null
     */
    public static function fixed(Request $request, array|ShownRefusal $sets, array $records): array|ShownRefusal|null
    {
        $key = FormInput::query($request, MailingListInput::SET);
        if ($key === null) {
            return null;
        }
        if ($sets instanceof ShownRefusal) {
            return $sets;
        }
        $set = $sets[$key] ?? null;
        if ($set === null || PeopleSetKey::tryFrom($key) === null) {
            return self::invalidArgument(MailingListInput::SET_FIELD, 'Choose who is in the channel.');
        }
        if (! $set->recordType instanceof PeopleSetRecordType) {
            return ['set' => $key, 'field' => null, 'recordId' => null, 'words' => DirectorySyncWords::fixedPart($set, null)];
        }
        $field = MailingListInput::recordField($set->recordType);
        $choices = $records[$set->recordType->value] ?? [];
        if ($choices instanceof ShownRefusal) {
            return $choices;
        }
        $recordId = FormInput::query($request, $field);
        if ($recordId === null || ! isset($choices[$recordId])) {
            return self::invalidArgument(MailingListInput::RECORD_FIELD, 'Choose the '.strtolower(MailingListWords::recordLabel($set->recordType)).'.');
        }

        return ['set' => $key, 'field' => $field, 'recordId' => $recordId, 'words' => DirectorySyncWords::fixedPart($set, $choices[$recordId])];
    }

    /**
     * The form's address a refusal opens again: with the set and its record fixed where the form was sent
     * fixed, so it is drawn as it was, and where its page was opened from, from the query or, after the dialog
     * that confirms it is the person, the form's fields ({@see OpenedFrom::keptOrSent()}), as a query value.
     *
     * @param  Request  $request  The form sent.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the field of each set's record.
     */
    public static function formAgain(Request $request, UrlGenerator $urls, array $sets): string
    {
        $kept = OpenedFrom::keptOrSent($request);
        $key = FormInput::filled($request, self::PROGRAM_DIRECTORY) !== null ? self::COMPLETERS : FormInput::text($request, MailingListInput::SET);
        if (FormInput::text($request, self::FIXED) !== '1' || $key === '') {
            return $urls->route('admin.directorySyncs.new', $kept);
        }
        $query = [MailingListInput::SET => $key];
        $recordType = ($sets[$key] ?? null)?->recordType;
        if ($recordType instanceof PeopleSetRecordType) {
            $field = MailingListInput::recordField($recordType);
            $query[$field] = FormInput::text($request, $field);
        }

        return $urls->route('admin.directorySyncs.new', [...$query, ...$kept]);
    }

    /**
     * The query of the form's page that its form is sent with, so a refusal or the dialog that confirms it is the
     * person draws the page as it was opened: the part of the directory its address fixes, by the set's key and
     * its record's id, and where it was opened from ({@see OpenedFrom::kept()}), each only as a query value.
     *
     * @param  Request  $request  The page's request.
     * @return array<string, string>
     */
    public static function query(Request $request): array
    {
        $query = [];
        foreach ([MailingListInput::SET, ...array_map(static fn (PeopleSetRecordType $type): string => MailingListInput::recordField($type), PeopleSetRecordType::cases())] as $field) {
            $value = FormInput::query($request, $field);
            if ($value !== null && strlen($value) <= self::LONGEST) {
                $query[$field] = $value;
            }
        }

        return [...$query, ...OpenedFrom::kept($request)];
    }

    /**
     * Where an add goes once the directory sync is made: the page of the program its part of the directory was
     * fixed to, by the program's id the form was sent with, so the program's Synced program directory card shows
     * it; the Directory sync page otherwise.
     *
     * @param  Request  $request  The form sent.
     * @param  UrlGenerator  $urls  The program's page and the Directory sync page.
     */
    public static function addedTo(Request $request, UrlGenerator $urls): string
    {
        $programId = FormInput::filled($request, MailingListInput::recordField(PeopleSetRecordType::Program));
        if (FormInput::text($request, self::FIXED) !== '1' || $programId === null || preg_match(Ids::REGEX, $programId) !== 1) {
            return $urls->route('admin.directorySyncs.index');
        }

        return $urls->route('admin.programs.show', ['programId' => $programId]);
    }

    /**
     * Where an add or a stop goes back to: the page of the program it was sent for, where it was sent
     * from that page, as its Referer says ({@see RefererPage}), so the program's Synced program directory card is redrawn in
     * channel; the page given otherwise.
     *
     * @param  Request  $request  The form or the confirm sent, with the program's id where a program's page drew it.
     * @param  UrlGenerator  $urls  The program's page.
     * @param  string  $otherwise  Where it goes from anywhere else.
     */
    public static function backTo(Request $request, UrlGenerator $urls, string $otherwise): string
    {
        $programId = FormInput::filled($request, MailingListInput::recordField(PeopleSetRecordType::Program));
        if ($programId === null || preg_match(Ids::REGEX, $programId) !== 1) {
            return $otherwise;
        }

        return RefererPage::at($request, $urls->route('admin.programs.show', ['programId' => $programId])) ?? $otherwise;
    }

    /**
     * A form that cannot be sent, answered as the API answers a malformed field.
     *
     * @param  string  $field  The field at fault, as the operation names it.
     * @param  string  $sentence  What to do.
     */
    private static function invalidArgument(string $field, string $sentence): ShownRefusal
    {
        return new ShownRefusal(RefusalCode::InvalidArgument->value, $sentence, [$field => $sentence]);
    }
}
