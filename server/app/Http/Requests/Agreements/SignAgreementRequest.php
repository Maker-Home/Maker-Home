<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of signing an agreement (docs/design.md AGR-2, AGR-5, AGR-8): the agreement, the number of
 * the version read, which must be the current one, and the name as signed.
 */
#[Describes('The key of the agreement signed.', field: 'agreementKey')]
#[Describes('The number of the version read and signed, which must be the agreement\'s current version.', field: 'versionNumber')]
#[Describes('The name, as typed by whoever signs: the person, or their guardian signing for them. One line that holds at least one letter, of any script.', field: 'nameAsSigned', checkedBeyondRules: true)]
#[Example(['agreementKey' => 'liabilityWaiver', 'versionNumber' => 1, 'nameAsSigned' => 'Example Person'])]
final class SignAgreementRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'agreementKey' => ['required', 'string', AgreementFields::KEY_PATTERN],
            'versionNumber' => ['required', 'integer:strict', 'min:1'],
            'nameAsSigned' => ['required', 'string', 'min:1', AgreementFields::ONE_LINE, AgreementFields::NAME_MAX],
        ];
    }

    /**
     * The check the rules cannot state: a name as signed holds a letter, of any script, and is one line.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['nameAsSigned' => function (Validator $validator): void {
            $value = $this->input('nameAsSigned');
            $problem = is_string($value) ? AgreementFields::nameAsSignedProblem($value) : null;
            if ($problem !== null) {
                $validator->errors()->add('nameAsSigned', $problem);
            }
        }];
    }

    /**
     * The agreement's key.
     */
    public function agreementKey(): string
    {
        return (string) $this->validated('agreementKey');
    }

    /**
     * The number of the version signed.
     */
    public function versionNumber(): int
    {
        return (int) $this->validated('versionNumber');
    }

    /**
     * The name as signed.
     */
    public function nameAsSigned(): string
    {
        return (string) $this->validated('nameAsSigned');
    }
}
