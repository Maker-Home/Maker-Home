<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\InputDefault;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making a mailing list (MSG-3): its name, what it is for, its type, the set of
 * people a computed list is, whether the public may ask to join a subscribed one, and who is in charge of
 * it, which for a list made here is this system.
 */
#[Describes('What the list is called, one line.', field: 'name')]
#[Describes('What the list is for, shown to people choosing it.', field: 'description')]
#[InputDefault('description', '')]
#[Describes('A computed list follows the roll by itself; a subscribed list is joined and left.', field: 'type')]
#[Describes('The set of people a computed list is, sent exactly for a computed list. A set that is no part\'s, or a plan or role not on record, is refused with unknownReference.', field: 'peopleSet', checkedBeyondRules: true)]
#[Describes('The set of people.', field: 'peopleSet.set')]
#[Describes('The id of the plan, role, certification or session in use the set names, sent exactly for a set that names one: its type is the set\'s recordType.', field: 'peopleSet.recordId')]
#[Describes('Whether the public may ask to join it: a subscribed list only.', field: 'openToPublic', checkedBeyondRules: true)]
#[InputDefault('openToPublic', false)]
#[Describes('system, the one value: a list made here is in this system\'s charge.', field: 'inCharge')]
#[InputDefault('inCharge', 'system')]
#[Example(['name' => 'Newsletter', 'description' => 'News once a month.', 'type' => 'subscribed', 'openToPublic' => true])]
#[IdTypedBy('peopleSet.recordId', 'peopleSet.key')]
final class CreateMailingListRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:'.MailingListFields::NAME_MAX, MailingListFields::LINE_PATTERN],
            'description' => ['sometimes', 'string', 'max:'.MailingListFields::DESCRIPTION_MAX, MailingListFields::TEXT_PATTERN],
            'type' => ['required', Rule::enum(MailingListType::class)],
            'peopleSet' => ['sometimes', 'array', 'min:1'],
            'peopleSet.set' => ['required_with:peopleSet', Rule::enum(PeopleSetKey::class)->except([...PeopleSetKey::documentsAlone(), ...PeopleSetKey::sessionsAlone()])],
            'peopleSet.recordId' => ['sometimes', 'string', MailingListFields::ID_PATTERN],
            'openToPublic' => ['sometimes', 'boolean:strict'],
            'inCharge' => ['sometimes', 'string', 'in:'.MailingListCharge::System->value],
        ];
    }

    /**
     * The checks the rules cannot state: a set is sent exactly for a computed list and names a plan or a
     * role exactly where it is a set that names one, and only a subscribed list is open to the public.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $type = MailingListType::tryFrom(is_string($this->input('type')) ? $this->input('type') : '');
        $set = $this->input('peopleSet');
        $open = $this->input('openToPublic');

        return [
            'peopleSet' => static function (Validator $validator) use ($type, $set): void {
                if ($type === null) {
                    return;
                }
                if (($type === MailingListType::Computed) !== is_array($set)) {
                    $validator->errors()->add('peopleSet', $type === MailingListType::Computed ? 'A computed list names its set of people.' : 'A subscribed list names no set of people.');

                    return;
                }
                $key = is_array($set) && is_string($set['set'] ?? null) ? PeopleSetKey::tryFrom($set['set']) : null;
                if ($key !== null && $key->namesRecord() !== array_key_exists('recordId', $set)) {
                    $validator->errors()->add('peopleSet', $key->namesRecord() ? 'This set names a record: send its id as recordId.' : 'This set names no record: send no recordId.');
                }
            },
            'openToPublic' => static function (Validator $validator) use ($type, $open): void {
                if ($open === true && $type === MailingListType::Computed) {
                    $validator->errors()->add('openToPublic', 'Only a list people join can be open to the public.');
                }
            },
        ];
    }

    /**
     * The list asked for.
     */
    public function writing(): MailingListWriting
    {
        $set = $this->validated('peopleSet');
        $choice = null;
        if (is_array($set)) {
            $recordId = $set['recordId'] ?? null;
            $choice = new PeopleSetChoice(PeopleSetKey::from((string) $set['set']), is_string($recordId) ? $recordId : null);
        }

        return new MailingListWriting(
            (string) $this->validated('name'),
            (string) $this->validated('description', InputDefault::of(self::class, 'description')),
            MailingListType::from((string) $this->validated('type')),
            $choice,
            $this->validated('openToPublic', InputDefault::of(self::class, 'openToPublic')) === true,
        );
    }
}
