<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\CreateDirectorySyncRequest;
use App\ApiClient\CreateDirectorySyncRequestPeopleSet;
use App\ApiClient\CreateDirectorySyncRequestPeopleSetSet;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecordType;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\MailingLists\MailingListInput;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\MailingListWords;
use App\Support\Admin\RefererPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the form that adds a directory sync holds (docs/design.md SLK-4): an existing channel, chosen
 * by its chat plugin and the chat service's own id for it as listChatChannels gave them ({@see self::choice()}),
 * or a new one by its name, private or not, at the one plugin the listed channels come from; and the set
 * of people it follows, with the record a set of one plan, role, certification or event names, chosen in
 * the field of its type as the mailing list form has it. A form that cannot be sent at all (neither type
 * of channel, no channel chosen, no set, a set that names a record with none chosen) is answered here as
 * the API answers a malformed field, on that field; the API judges everything else.
 *
 * The form can be opened with its set of people fixed, by the set's key and its record's id in the query
 * of its address, as its fields name them ({@see self::fixed()}): a course's page opens it so for the people
 * who completed the course. The fixed set is checked against the sets and records the form would offer,
 * and sent as hidden fields with {@see self::FIXED}, so its refusal opens the form fixed again.
 */
final readonly class DirectorySyncInput
{
    /** The choice of an existing channel or a new one. */
    public const string CHANNEL = 'channel';

    /** The choice of an existing channel. */
    public const string EXISTING = 'existing';

    /** The choice of a new channel. */
    public const string NEW = 'new';

    /** The field of the existing channel chosen, as the operation names it in a refusal. */
    public const string PLACE = 'place';

    /** The field of a new channel's name. */
    public const string NAME = 'name';

    /** The tick that makes a new channel private. */
    public const string PRIVATE = 'private';

    /** The field of the plugin a new channel is made at, drawn only where the listed channels come from one. */
    public const string PLUGIN = 'pluginId';

    /** The mark of a form sent with its set of people fixed. */
    public const string FIXED = 'fixed';

    /** What stands between the plugin's id and the channel's in an existing channel's choice. */
    private const string BETWEEN = ':';

    /**
     * The value an existing channel is chosen by: its plugin's id, then the chat service's id for it.
     *
     * @param  string  $pluginId  The chat plugin's id, as listChatChannels gave it.
     * @param  string  $place  The chat service's own id for the channel, as listChatChannels gave it.
     */
    public static function choice(string $pluginId, string $place): string
    {
        return $pluginId.self::BETWEEN.$place;
    }

    /**
     * The new directory sync, as createDirectorySync takes it.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the type of record each is chosen with.
     * @return CreateDirectorySyncRequest|ShownRefusal `malformed`, on its field, for a form that cannot be sent.
     */
    public static function toCreate(Request $request, array $sets): CreateDirectorySyncRequest|ShownRefusal
    {
        $type = FormInput::text($request, self::CHANNEL);
        if ($type !== self::EXISTING && $type !== self::NEW) {
            return self::malformed(self::CHANNEL, 'Choose an existing channel or a new one.');
        }
        $key = FormInput::text($request, MailingListInput::SET);
        $set = $sets[$key] ?? null;
        $setKey = CreateDirectorySyncRequestPeopleSetSet::tryFrom($key);
        if ($set === null || $setKey === null) {
            return self::malformed(MailingListInput::SET_FIELD, 'Choose who is in the channel.');
        }
        $recordId = Omitted::Field;
        if ($set->recordType instanceof PeopleSetRecordType) {
            $recordId = FormInput::filled($request, MailingListInput::recordField($set->recordType));
            if ($recordId === null) {
                return self::malformed(MailingListInput::RECORD_FIELD, 'Choose the '.strtolower(MailingListWords::recordLabel($set->recordType)).'.');
            }
        }
        $peopleSet = new CreateDirectorySyncRequestPeopleSet($setKey, $recordId);
        if ($type === self::NEW) {
            $pluginId = FormInput::filled($request, self::PLUGIN);
            if ($pluginId === null) {
                return self::malformed(self::CHANNEL, 'Choose an existing channel.');
            }

            return new CreateDirectorySyncRequest($pluginId, $peopleSet, channelName: FormInput::text($request, self::NAME), channelPrivate: FormInput::ticked($request, self::PRIVATE));
        }
        $chosen = explode(self::BETWEEN, FormInput::text($request, self::PLACE), 2);
        if (count($chosen) !== 2 || $chosen[0] === '' || $chosen[1] === '') {
            return self::malformed(self::PLACE, 'Choose a channel.');
        }

        return new CreateDirectorySyncRequest($chosen[0], $peopleSet, place: $chosen[1]);
    }

    /**
     * The set of people the form's address fixes, checked against what the form would offer: null where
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
            return self::malformed(MailingListInput::SET_FIELD, 'Choose who is in the channel.');
        }
        if (! $set->recordType instanceof PeopleSetRecordType) {
            return ['set' => $key, 'field' => null, 'recordId' => null, 'words' => MailingListWords::set($set)];
        }
        $field = MailingListInput::recordField($set->recordType);
        $choices = $records[$set->recordType->value] ?? [];
        if ($choices instanceof ShownRefusal) {
            return $choices;
        }
        $recordId = FormInput::query($request, $field);
        if ($recordId === null || ! isset($choices[$recordId])) {
            return self::malformed(MailingListInput::RECORD_FIELD, 'Choose the '.strtolower(MailingListWords::recordLabel($set->recordType)).'.');
        }

        return ['set' => $key, 'field' => $field, 'recordId' => $recordId, 'words' => DirectorySyncWords::fixedPeople($set, $choices[$recordId])];
    }

    /**
     * The form's address a refusal opens again: with the set and its record fixed where the form was sent
     * fixed, so it is drawn as it was.
     *
     * @param  Request  $request  The form sent.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the field of each set's record.
     */
    public static function formAgain(Request $request, UrlGenerator $urls, array $sets): string
    {
        $key = FormInput::text($request, MailingListInput::SET);
        if (FormInput::text($request, self::FIXED) !== '1' || $key === '') {
            return $urls->route('admin.directorySyncs.new');
        }
        $query = [MailingListInput::SET => $key];
        $recordType = ($sets[$key] ?? null)?->recordType;
        if ($recordType instanceof PeopleSetRecordType) {
            $field = MailingListInput::recordField($recordType);
            $query[$field] = FormInput::text($request, $field);
        }

        return $urls->route('admin.directorySyncs.new', $query);
    }

    /**
     * Where an add or a delete goes back to: the page of the course it was sent for, where it was sent
     * from that page, as its Referer says ({@see RefererPage}), so the course's Channel card is redrawn in
     * place; the page given otherwise.
     *
     * @param  Request  $request  The form or the confirm sent, with the course's id where a course's page drew it.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  string  $otherwise  Where it goes from anywhere else.
     */
    public static function backTo(Request $request, UrlGenerator $urls, string $otherwise): string
    {
        $courseId = FormInput::filled($request, MailingListInput::recordField(PeopleSetRecordType::Course));
        if ($courseId === null || preg_match('/^[A-Za-z0-9]{22,64}$/', $courseId) !== 1) {
            return $otherwise;
        }

        return RefererPage::at($request, $urls->route('admin.courses.show', ['courseId' => $courseId])) ?? $otherwise;
    }

    /**
     * A form that cannot be sent, answered as the API answers a malformed field.
     *
     * @param  string  $field  The field at fault, as the operation names it.
     * @param  string  $sentence  What to do.
     */
    private static function malformed(string $field, string $sentence): ShownRefusal
    {
        return new ShownRefusal(RefusalCode::Malformed->value, $sentence, [$field => $sentence]);
    }
}
