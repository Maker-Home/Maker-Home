<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ChangeDirectorySyncRequestPeopleSetSet;
use App\ApiClient\ChangeMailingListRequest;
use App\ApiClient\CreateMailingListRequest;
use App\ApiClient\CreateMailingListRequestPeopleSet;
use App\ApiClient\MailingListPeopleSet;
use App\ApiClient\MailingListType;
use App\ApiClient\MailingListView;
use App\ApiClient\Omitted;
use App\ApiClient\PeopleSetRecordType;
use App\ApiClient\RefusalCode;
use App\Support\Admin\FormInput;
use App\Support\Admin\MailingListWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the mailing list form holds (docs/design.md MSG-3): its name, what it is for, its type, and for a
 * computed list the set of people it follows with the record a set of one plan, role, certification or
 * session names, or for a subscribed list whether the public may ask to join it. A record is chosen in the
 * field of its type ({@see self::recordField()}), so each type keeps its own choice while the set
 * changes. A form that cannot be sent at all (no type, a computed list with no set, a set that names a
 * record with none chosen) is answered here as the API answers a malformed field, on that field; the API
 * judges everything else. A change sends the name, what the list is for where something is said, and for
 * a subscribed list whether the public may ask to join it: the type and the people never change.
 */
final readonly class MailingListInput
{
    /** The field of the name. */
    public const string NAME = 'name';

    /** The field of what the list is for. */
    public const string DESCRIPTION = 'description';

    /** The field of the type. */
    public const string TYPE = 'type';

    /** The field of the set of people chosen. */
    public const string SET = 'set';

    /** The tick that opens a subscribed list to the public. */
    public const string OPEN_TO_PUBLIC = 'openToPublic';

    /** The set, as the operation names it in a refusal. */
    public const string SET_FIELD = 'peopleSet.set';

    /** The record a set names, as the operation names it in a refusal. */
    public const string RECORD_FIELD = 'peopleSet.recordId';

    /**
     * The field a record of one type is chosen in.
     *
     * @param  PeopleSetRecordType  $type  The type of record.
     */
    public static function recordField(PeopleSetRecordType $type): string
    {
        return $type->value.'Id';
    }

    /**
     * The new list, as createMailingList takes it.
     *
     * @param  Request  $request  The form.
     * @param  array<string, MailingListPeopleSet>  $sets  The sets listPeopleSets gives, by key, which say the type of record each is chosen with.
     * @return CreateMailingListRequest|ShownRefusal `invalidArgument`, on its field, for a form that cannot be sent.
     */
    public static function toCreate(Request $request, array $sets): CreateMailingListRequest|ShownRefusal
    {
        $type = MailingListType::tryFrom(FormInput::text($request, self::TYPE));
        if ($type === null) {
            return self::invalidArgument(self::TYPE, 'Choose the type of list.');
        }
        $name = FormInput::text($request, self::NAME);
        $description = FormInput::filled($request, self::DESCRIPTION) ?? Omitted::Field;
        if ($type === MailingListType::Subscribed) {
            return new CreateMailingListRequest($name, $type, $description, openToPublic: FormInput::ticked($request, self::OPEN_TO_PUBLIC));
        }
        $key = FormInput::text($request, self::SET);
        $set = $sets[$key] ?? null;
        $setKey = ChangeDirectorySyncRequestPeopleSetSet::tryFrom($key);
        if ($set === null || $setKey === null) {
            return self::invalidArgument(self::SET_FIELD, 'Choose who is on the list.');
        }
        $recordId = Omitted::Field;
        if ($set->recordType instanceof PeopleSetRecordType) {
            $recordId = FormInput::filled($request, self::recordField($set->recordType));
            if ($recordId === null) {
                return self::invalidArgument(self::RECORD_FIELD, 'Choose the '.strtolower(MailingListWords::recordLabel($set->recordType)).'.');
            }
        }

        return new CreateMailingListRequest($name, $type, $description, new CreateMailingListRequestPeopleSet($setKey, $recordId));
    }

    /**
     * The change of a list, as changeMailingList takes it.
     *
     * @param  Request  $request  The form.
     * @param  MailingListView  $list  The list as it stands, whose type says whether the public may be asked.
     */
    public static function toChange(Request $request, MailingListView $list): ChangeMailingListRequest
    {
        return new ChangeMailingListRequest(
            FormInput::text($request, self::NAME),
            FormInput::filled($request, self::DESCRIPTION) ?? Omitted::Field,
            $list->type === MailingListType::Subscribed ? FormInput::ticked($request, self::OPEN_TO_PUBLIC) : Omitted::Field,
        );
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
