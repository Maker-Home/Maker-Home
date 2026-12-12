<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Http\Requests\ApiRequest;
use App\Services\People\ProfileFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\People\NewProfileField;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making a field the organization defines (docs/design.md MEM-13, DIR-1): its key, never `new`, its name,
 * its type and, for a type that chooses from a list, its choices, who sees a person's value of it, and
 * whether a member may show their value in the website directory. Beyond the rules, a field only admins see
 * is never offered in the website directory, and the choices are checked where the field is made.
 */
#[Describes('The key that names it in a path: a lower-case letter, then letters and digits. It never changes, and a retired field keeps it. The key `new` is refused as invalidArgument, naming it.', field: 'key', checkedBeyondRules: true)]
#[Describes('Its name, as a person reads it.', field: 'name')]
#[Describes('What a person\'s value of it is: a line of text, a number, a date, yes or no, one choice from its list, or several choices from it. It never changes.', field: 'type')]
#[Describes('Its choices, in the order people see them: 1 to 100 texts, each one line of up to 100 characters, its ends trimmed, no two alike whatever their case. Needed for a field of type choice or multipleChoice and refused for the others, each as invalidArgument naming it, or naming the one choice at fault.', field: 'choices')]
#[Describes('Who sees a person\'s value of it.', field: 'visibility')]
#[Describes('True to let a member show their value in the website directory and be found by it there. Refused for a field only admins see.', field: 'inWebsiteDirectory', checkedBeyondRules: true)]
#[InputDefault('inWebsiteDirectory', false)]
#[Example(['key' => 'interests', 'name' => 'What are your interests?', 'type' => 'multipleChoice', 'choices' => ['Wood shop', 'Electronics', 'Sewing and fiber arts'], 'visibility' => 'profile', 'inWebsiteDirectory' => true])]
final class CreateProfileFieldRequest extends ApiRequest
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
            'key' => ['required', 'string', ProfileFieldRules::KEY_PATTERN],
            'name' => ['required', 'string', 'min:1', ProfileFieldRules::NAME_MAX],
            'type' => ['required', Rule::enum(ProfileFieldType::class)],
            'choices' => ['sometimes', 'list'],
            'choices.*' => ['string'],
            'visibility' => ['required', Rule::enum(ProfileFieldVisibility::class)],
            'inWebsiteDirectory' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'key' => function (Validator $validator): void {
                if ($this->input('key') === ProfileFieldRules::RESERVED_KEY) {
                    $validator->errors()->add('key', ProfileFieldRules::RESERVED_KEY_REFUSED);
                }
            },
            'inWebsiteDirectory' => function (Validator $validator): void {
                $visibility = ProfileFieldVisibility::tryFrom((string) $this->input('visibility'));
                if ($this->input('inWebsiteDirectory') === true && $visibility !== null && ! $visibility->mayBeShownInWebsiteDirectory()) {
                    $validator->errors()->add('inWebsiteDirectory', ProfileFields::ADMIN_FIELD_IN_WEBSITE_DIRECTORY);
                }
            },
        ];
    }

    /**
     * The field asked for.
     */
    public function field(): NewProfileField
    {
        return new NewProfileField(
            (string) $this->validated('key'),
            (string) $this->validated('name'),
            ProfileFieldVisibility::from((string) $this->validated('visibility')),
            $this->validated('inWebsiteDirectory', InputDefault::of(self::class, 'inWebsiteDirectory')) === true,
            ProfileFieldType::from((string) $this->validated('type')),
            ProfileFieldRules::choicesSent($this),
        );
    }
}
