<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Validator;

/**
 * The input of changing a directory sync (docs/design.md SLK-4): the set of people it follows, the one thing
 * of it that changes. The channel, its name and its privacy are the chat service's, so a field naming them is
 * refused as every field not declared is.
 */
#[Describes('The set of people the channel follows from now on. A set that is no part\'s, or a plan or role not on record, is refused with unknownReference.', field: 'peopleSet', checkedBeyondRules: true)]
#[Describes('The set of people.', field: 'peopleSet.set')]
#[Describes('The id of the plan, role, certification or session in use the set names, sent exactly for a set that names one: its type is the set\'s recordType.', field: 'peopleSet.recordId')]
#[Example(['peopleSet' => ['set' => 'instructors']])]
#[IdTypedBy('peopleSet.recordId', 'peopleSet.key')]
final class ChangeDirectorySyncRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return DirectorySyncFields::peopleSetRules();
    }

    /**
     * The check the rules cannot state: a set names a record exactly where it is a set that names one.
     *
     * @return array<string, \Closure(Validator): void> The check by the field it can fail.
     */
    public function after(): array
    {
        return ['peopleSet' => DirectorySyncFields::peopleSetCheck($this->input('peopleSet'))];
    }

    /**
     * The set of people asked for.
     */
    public function peopleSet(): PeopleSetChoice
    {
        return DirectorySyncFields::peopleSet((array) $this->validated('peopleSet'));
    }
}
