<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Enums\Access\AccessAction;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PersonCheckedByOperation;
use App\Support\Contract\PresentedCredentialInput;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of the access check (ACC-8, ACC-14, API-11, LOG-3), in one of three forms: the
 * credential as it was scanned, with what the caller is doing; a person asked about at a tool or an
 * area, with `ask`; or `unlock` alone, by which a reader with a latch asks whether its own place is kept
 * unlocked now (EVT-39, HW-16). The credential is a secret, taken exactly as sent: any text of the right length is a
 * credential to decide on, and never a fault of the input, but for one of spaces alone, which the API
 * refuses as blank in every field. Exactly one of the credential and the person is sent, and at most one
 * of the tool and the area.
 */
#[PersonCheckedByOperation('personId', 'An ask about a person is answered only to a caller who sees what its answer tells of them, their account and their age, which the check asks itself.')]
#[Describes('Exactly what was scanned, with the line ending stripped and nothing else changed. Any text is taken but one of spaces alone: a scan that is no code is answered as a code not known, never refused. Sent with `start` or `ask` where no person is; never with `unlock`.', field: 'credential', checkedBeyondRules: true)]
#[Describes('The person asked about, by their id, with `ask` and a tool or an area; sent where no credential is, and never with one. A person the caller may not see is answered as an id that names nobody.', field: 'personId', checkedBeyondRules: true)]
#[Describes('What the caller is doing: start, a credential was scanned and the caller acts on the answer; ask, the caller asks what the answer is and nothing is acted on; unlock, hardware with a latch asks whether its own place is kept unlocked now. Every check is recorded with its action. A start or an ask sends a credential or a person; an unlock sends nothing else.', field: 'action', checkedBeyondRules: true)]
#[Describes('The tool asked about, with `ask`; needed, or an area, where a person is asked about. Hardware asks where it is located and names no place.', field: 'toolId', checkedBeyondRules: true)]
#[Describes('The area asked about, with `ask`; never sent with a tool. Hardware asks where it is located and names no place.', field: 'areaId', checkedBeyondRules: true)]
#[Example(['credential' => 'sample-scanned-code', 'action' => 'start'])]
#[PresentedCredentialInput('credential')]
final class CheckAccessRequest extends ApiRequest
{
    /** The most characters a credential may have. */
    public const int LONGEST_CREDENTIAL = 512;

    /**
     * The credential or the person, the action, and the place.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'credential' => ['sometimes', 'string', 'min:1', 'max:'.self::LONGEST_CREDENTIAL],
            'personId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'action' => ['required', Rule::enum(AccessAction::class)],
            'toolId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The checks the rules cannot state: a start or an ask sends a credential or a person, an unlock sends
     * neither and names no place, a credential and a person are not both sent, a tool and an area are not
     * both sent, and a person is asked about at a tool or an area.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'action' => function (Validator $validator): void {
                $sent = array_values(array_filter(['credential', 'personId', 'toolId', 'areaId'], fn (string $field): bool => $this->has($field)));
                if ($this->input('action') === AccessAction::Unlock->value && $sent !== []) {
                    $validator->errors()->add('action', 'An unlock asks for the reader\'s own place: send no credential, person, tool or area.');
                }
            },
            'credential' => function (Validator $validator): void {
                if ($this->input('action') !== AccessAction::Unlock->value && ! $this->has('credential') && ! $this->has('personId')) {
                    $validator->errors()->add('credential', 'Send the code scanned, or a person to ask about.');
                }
            },
            'personId' => function (Validator $validator): void {
                if ($this->has('personId') && $this->has('credential')) {
                    $validator->errors()->add('personId', 'Send a credential or a person, not both.');
                }
            },
            'areaId' => function (Validator $validator): void {
                if ($this->has('toolId') && $this->has('areaId')) {
                    $validator->errors()->add('areaId', 'Send a tool or an area, not both.');
                }
            },
            'toolId' => function (Validator $validator): void {
                if ($this->has('personId') && ! $this->has('toolId') && ! $this->has('areaId')) {
                    $validator->errors()->add('toolId', 'A person is asked about at a tool or an area.');
                }
            },
        ];
    }

    /**
     * The credential as it was scanned, a secret; null where a person is asked about.
     */
    public function credential(): ?string
    {
        $value = $this->validated('credential');

        return is_string($value) ? $value : null;
    }

    /**
     * The person asked about, by public id; null where a credential was sent.
     */
    public function personId(): ?string
    {
        $value = $this->validated('personId');

        return is_string($value) ? $value : null;
    }

    /**
     * What the caller is doing.
     */
    public function action(): AccessAction
    {
        $value = $this->validated('action');

        return AccessAction::from(is_string($value) ? $value : '');
    }

    /**
     * The tool named, by public id; null for none.
     */
    public function toolId(): ?string
    {
        $value = $this->validated('toolId');

        return is_string($value) ? $value : null;
    }

    /**
     * The area named, by public id; null for none.
     */
    public function areaId(): ?string
    {
        $value = $this->validated('areaId');

        return is_string($value) ? $value : null;
    }
}
