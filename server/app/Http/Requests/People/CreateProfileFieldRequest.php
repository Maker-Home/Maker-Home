<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\ProfileFieldVisibility;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\People\NewProfileField;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making a field the organization defines (docs/design.md MEM-13, DIR-1): its key, its name,
 * who sees a person's value of it, and whether a member may show their value in the website directory. Beyond the
 * rules, a field only admins see is never offered in the website directory.
 */
#[Describes('The key that names it in a path: a lower-case letter, then letters and digits. It never changes, and a retired field keeps it.', field: 'key')]
#[Describes('Its name, as a person reads it.', field: 'name')]
#[Describes('Who sees a person\'s value of it.', field: 'visibility')]
#[Describes('True to let a member show their value in the website directory and be found by it there. Refused for a field only admins see.', field: 'inWebsiteDirectory', checkedBeyondRules: true)]
#[InputDefault('inWebsiteDirectory', false)]
#[Example(['key' => 'skills', 'name' => 'Skills', 'visibility' => 'profile', 'inWebsiteDirectory' => true])]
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
        return ['inWebsiteDirectory' => function (Validator $validator): void {
            $visibility = ProfileFieldVisibility::tryFrom((string) $this->input('visibility'));
            if ($this->input('inWebsiteDirectory') === true && $visibility !== null && ! $visibility->mayBeShownInWebsiteDirectory()) {
                $validator->errors()->add('inWebsiteDirectory', 'A field only admins see is never shown in the website directory.');
            }
        }];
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
        );
    }
}
