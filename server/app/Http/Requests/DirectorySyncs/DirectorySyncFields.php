<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Contracts\Capabilities\MessageDestination;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\OneLine;
use App\Support\Api\InputIdNames;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the channels part's form requests share (docs/design.md SLK-4): the shape of an id here, of a
 * channel's id at a chat service, of a channel's name, and of the set of people a directory sync follows,
 * which making one and changing one both take.
 */
final class DirectorySyncFields
{
    /** What an id of this system's is: a plugin's, a plan's or a role's. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** What a channel's id at a chat service is, as the interface has it. */
    public const string CHANNEL_ID_PATTERN = 'regex:'.MessageDestination::ID;

    /** The longest name of a channel. */
    public const int NAME_MAX = MessageDestination::NAME_MOST;

    /** One line of text. */
    public const string LINE_PATTERN = OneLine::PATTERN;

    /** The longest cursor of the list of chat channels, which carries a chat service's own. */
    public const int CURSOR_MAX = 2048;

    /**
     * The rules of the set of people a directory sync follows, a field that is needed.
     *
     * @return array<string, list<mixed>>
     */
    public static function peopleSetRules(): array
    {
        return [
            'peopleSet' => ['required', 'array', 'min:1'],
            'peopleSet.set' => ['required', Rule::enum(PeopleSetKey::class)->except([...PeopleSetKey::documentsAlone(), ...PeopleSetKey::sessionsAlone()])],
            'peopleSet.recordId' => ['sometimes', 'string', self::ID_PATTERN],
        ];
    }

    /**
     * The check the rules cannot state: a set names a record exactly where it is a set that names one.
     *
     * @param  array<array-key, mixed>|scalar|null  $set  The field as sent, whatever its shape.
     * @return \Closure(Validator): void
     */
    public static function peopleSetCheck(mixed $set): \Closure
    {
        return static function (Validator $validator) use ($set): void {
            $key = is_array($set) && is_string($set['set'] ?? null) ? PeopleSetKey::tryFrom($set['set']) : null;
            if ($key !== null && $key->namesRecord() !== array_key_exists('recordId', $set)) {
                $validator->errors()->add('peopleSet', $key->namesRecord() ? 'This set names a record: send its id as recordId.' : 'This set names no record: send no recordId.');
            }
        };
    }

    /**
     * The set of people a valid field names.
     *
     * @param  array<array-key, mixed>  $set  The field, validated.
     */
    public static function peopleSet(array $set): PeopleSetChoice
    {
        $recordId = $set['recordId'] ?? null;

        return new PeopleSetChoice(PeopleSetKey::from((string) $set['set']), is_string($recordId) ? $recordId : null);
    }
}
