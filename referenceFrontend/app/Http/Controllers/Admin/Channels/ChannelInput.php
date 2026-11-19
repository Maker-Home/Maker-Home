<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Channels;

use App\ApiClient\CreateAutomaticChannelRequest;
use App\ApiClient\CreateAutomaticChannelRequestPeopleSet;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PeopleSetRecordType;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\MailingLists\MailingListInput;
use App\Support\Admin\FormInput;
use App\Support\Admin\MailingListWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the form that adds an automatic channel holds (docs/design.md SLK-4): an existing channel, chosen
 * by its chat plugin and the chat service's own id for it as listChatChannels gave them ({@see self::choice()}),
 * or a new one by its name, private or not, at the one plugin the listed channels come from; and the set
 * of people it follows, with the record a set of one plan, role, certification or event names, chosen in
 * the field of its type as the mailing list form has it. A form that cannot be sent at all (neither type
 * of channel, no channel chosen, no set, a set that names a record with none chosen) is answered here as
 * the API answers a malformed field, on that field; the API judges everything else.
 */
final readonly class ChannelInput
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
     * The new automatic channel, as createAutomaticChannel takes it.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the type of record each is chosen with.
     * @return CreateAutomaticChannelRequest|ShownRefusal `malformed`, on its field, for a form that cannot be sent.
     */
    public static function toCreate(Request $request, array $sets): CreateAutomaticChannelRequest|ShownRefusal
    {
        $type = FormInput::text($request, self::CHANNEL);
        if ($type !== self::EXISTING && $type !== self::NEW) {
            return self::malformed(self::CHANNEL, 'Choose an existing channel or a new one.');
        }
        $key = FormInput::text($request, MailingListInput::SET);
        $set = $sets[$key] ?? null;
        $setKey = PeopleSetKey::tryFrom($key);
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
        $peopleSet = new CreateAutomaticChannelRequestPeopleSet($setKey, $recordId);
        if ($type === self::NEW) {
            $pluginId = FormInput::filled($request, self::PLUGIN);
            if ($pluginId === null) {
                return self::malformed(self::CHANNEL, 'Choose an existing channel.');
            }

            return new CreateAutomaticChannelRequest($pluginId, $peopleSet, name: FormInput::text($request, self::NAME), private: FormInput::ticked($request, self::PRIVATE));
        }
        $chosen = explode(self::BETWEEN, FormInput::text($request, self::PLACE), 2);
        if (count($chosen) !== 2 || $chosen[0] === '' || $chosen[1] === '') {
            return self::malformed(self::PLACE, 'Choose a channel.');
        }

        return new CreateAutomaticChannelRequest($chosen[0], $peopleSet, place: $chosen[1]);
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
