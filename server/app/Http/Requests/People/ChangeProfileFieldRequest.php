<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\ProfileFieldVisibility;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\People\ProfileFieldChange;
use Illuminate\Validation\Rule;

/**
 * The input of changing a field the organization defines (MEM-13, DIR-1): its name, who
 * sees a value of it, whether a member may show their value in the website directory, and the choices of a
 * field of a type that has them. Its key and its type never change, and each is refused as a field the
 * operation does not take.
 * Only the fields sent are changed, and a change that sends none is refused.
 */
#[Example(['name' => 'T-shirt size', 'visibility' => 'admin', 'inWebsiteDirectory' => false, 'choices' => ['S', 'M', 'L', 'XL']])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('Its name, as a person reads it.', field: 'name')]
#[Describes('Who sees a person\'s value of it from now on, the values set before included. A class wider than the field\'s is refused while it has values; a narrower one is taken.', field: 'visibility')]
#[Describes('Whether a member may show their value in the website directory. A field that is, or would be, one only admins see is refused as invalidArgument naming this field while it is offered there.', field: 'inWebsiteDirectory')]
#[Describes('Its whole list of choices as it will stand, in the order people see them, with the rules of making a field: for a field of type choice or multipleChoice alone, and refused for the others. A choice taken off or reworded stays on each person who has it.', field: 'choices')]
final class ChangeProfileFieldRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', ProfileFieldRules::NAME_MAX],
            'visibility' => ['sometimes', Rule::enum(ProfileFieldVisibility::class)],
            'inWebsiteDirectory' => ['sometimes', 'boolean:strict'],
            'choices' => ['sometimes', 'list'],
            'choices.*' => ['string'],
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): ProfileFieldChange
    {
        $name = $this->validated('name');
        $visibility = $this->validated('visibility');
        $inWebsiteDirectory = $this->validated('inWebsiteDirectory');

        return new ProfileFieldChange(
            is_string($name) ? $name : null,
            is_string($visibility) ? ProfileFieldVisibility::from($visibility) : null,
            is_bool($inWebsiteDirectory) ? $inWebsiteDirectory : null,
            ProfileFieldRules::choicesSent($this),
        );
    }
}
