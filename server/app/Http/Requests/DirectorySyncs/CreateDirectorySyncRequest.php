<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\InputDefault;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making a channel a directory sync (docs/design.md SLK-4, D288): the chat plugin, the set of people
 * the channel follows, and either a channel that exists there or the name of one to make, private or not.
 */
#[Describes('The chat plugin the channel is at, by its id.', field: 'pluginId')]
#[Describes('The set of people the channel follows. A set that is no part\'s, or a plan or role not on record, is refused with unknownReference.', field: 'peopleSet', checkedBeyondRules: true)]
#[Describes('The set of people.', field: 'peopleSet.set')]
#[Describes('The id of the plan, role, certification or event in use the set names, sent exactly for a set that names one: its type is the set\'s recordType.', field: 'peopleSet.recordId')]
#[Describes('A channel that exists at the chat plugin, by the chat service\'s own id for it, as the list of chat channels gives it. Sent for an existing channel, and then channelName and channelPrivate are not.', field: 'place', checkedBeyondRules: true)]
#[Describes('The name of a channel the chat plugin makes, not blank. Sent for a new channel, and then place is not.', field: 'channelName', checkedBeyondRules: true)]
#[Describes('Whether a channel made is private: only its members see it. Sent only with channelName.', field: 'channelPrivate', checkedBeyondRules: true)]
#[InputDefault('channelPrivate', false)]
#[Example(['pluginId' => 'h4Tq9ZsLw2RxK7nVb5McJp', 'peopleSet' => ['set' => 'goodStandingOrGrace'], 'channelName' => 'members', 'channelPrivate' => true])]
#[IdTypedBy('peopleSet.recordId', 'peopleSet.key')]
final class CreateDirectorySyncRequest extends ApiRequest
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
            'pluginId' => ['required', 'string', DirectorySyncFields::ID_PATTERN],
            'peopleSet' => ['required', 'array', 'min:1'],
            'peopleSet.set' => ['required', Rule::enum(PeopleSetKey::class)->except(PeopleSetKey::documentsAlone())],
            'peopleSet.recordId' => ['sometimes', 'string', DirectorySyncFields::ID_PATTERN],
            'place' => ['sometimes', 'string', DirectorySyncFields::PLACE_PATTERN],
            'channelName' => ['sometimes', 'string', 'min:1', 'max:'.DirectorySyncFields::NAME_MAX, DirectorySyncFields::LINE_PATTERN],
            'channelPrivate' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state: a set names a record exactly where it is a set that names
     * one, a channel is named by its id or made by a name that is not blank, one and not both, and only a
     * channel made is made private.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $set = $this->input('peopleSet');
        $hasPlace = $this->has('place');
        $hasName = $this->has('channelName');
        $hasPrivate = $this->has('channelPrivate');
        $name = $this->input('channelName');

        return [
            'peopleSet' => static function (Validator $validator) use ($set): void {
                $key = is_array($set) && is_string($set['set'] ?? null) ? PeopleSetKey::tryFrom($set['set']) : null;
                if ($key !== null && $key->namesRecord() !== array_key_exists('recordId', $set)) {
                    $validator->errors()->add('peopleSet', $key->namesRecord() ? 'This set names a record: send its id as recordId.' : 'This set names no record: send no recordId.');
                }
            },
            'place' => static function (Validator $validator) use ($hasPlace, $hasName): void {
                if ($hasPlace === $hasName) {
                    $validator->errors()->add('place', 'Name a channel that exists by place, or a channel to make by channelName: one and not both.');
                }
            },
            'channelName' => static function (Validator $validator) use ($name): void {
                if (is_string($name) && trim($name) === '') {
                    $validator->errors()->add('channelName', 'A channel\'s name is not blank.');
                }
            },
            'channelPrivate' => static function (Validator $validator) use ($hasPrivate, $hasName): void {
                if ($hasPrivate && ! $hasName) {
                    $validator->errors()->add('channelPrivate', 'Only a channel made here is made private: send channelPrivate with channelName.');
                }
            },
        ];
    }

    /**
     * The channel asked for.
     */
    public function writing(): DirectorySyncWriting
    {
        $set = (array) $this->validated('peopleSet');
        $recordId = $set['recordId'] ?? null;
        $place = $this->validated('place');
        $name = $this->validated('channelName');

        return new DirectorySyncWriting(
            (string) $this->validated('pluginId'),
            new PeopleSetChoice(PeopleSetKey::from((string) $set['set']), is_string($recordId) ? $recordId : null),
            is_string($place) ? $place : null,
            is_string($name) ? $name : null,
            $this->validated('channelPrivate', InputDefault::of(self::class, 'channelPrivate')) === true,
        );
    }
}
