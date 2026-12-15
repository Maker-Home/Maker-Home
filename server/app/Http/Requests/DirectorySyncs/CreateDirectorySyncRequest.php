<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NotARecord;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use Illuminate\Validation\Validator;

/**
 * The input of making a channel a directory sync (docs/design.md SLK-4, D288): the chat plugin, the set of people
 * the channel follows, and either a channel that exists there or the name of one to make, private or not.
 */
#[NotARecord('channelId', 'The chat service\'s own id for a channel, and no record.')]
#[Describes('The chat plugin the channel is at, by its id.', field: 'pluginId')]
#[Describes('The set of people the channel follows. A set that is no part\'s, or a plan or role not on record, is refused with unknownReference.', field: 'peopleSet', checkedBeyondRules: true)]
#[Describes('The set of people.', field: 'peopleSet.set')]
#[Describes('The id of the plan, role, certification or session in use the set names, sent exactly for a set that names one: its type is the set\'s recordType.', field: 'peopleSet.recordId')]
#[Describes('A channel that exists at the chat plugin, by the chat service\'s own id for it, as the list of chat channels gives it. Sent for an existing channel, and then channelName and channelPrivate are not.', field: 'channelId', checkedBeyondRules: true)]
#[Describes('The name of a channel the chat plugin makes, not blank. Sent for a new channel, and then channel is not.', field: 'channelName', checkedBeyondRules: true)]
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
            ...DirectorySyncFields::peopleSetRules(),
            'channelId' => ['sometimes', 'string', DirectorySyncFields::CHANNEL_ID_PATTERN],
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
        $hasChannelId = $this->has('channelId');
        $hasName = $this->has('channelName');
        $hasPrivate = $this->has('channelPrivate');
        $name = $this->input('channelName');

        return [
            'peopleSet' => DirectorySyncFields::peopleSetCheck($set),
            'channelId' => static function (Validator $validator) use ($hasChannelId, $hasName): void {
                if ($hasChannelId === $hasName) {
                    $validator->errors()->add('channelId', 'Name a channel that exists by channelId, or a channel to make by channelName: one and not both.');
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
        $channelId = $this->validated('channelId');
        $name = $this->validated('channelName');

        return new DirectorySyncWriting(
            (string) $this->validated('pluginId'),
            DirectorySyncFields::peopleSet((array) $this->validated('peopleSet')),
            is_string($channelId) ? $channelId : null,
            is_string($name) ? $name : null,
            $this->validated('channelPrivate', InputDefault::of(self::class, 'channelPrivate')) === true,
        );
    }
}
