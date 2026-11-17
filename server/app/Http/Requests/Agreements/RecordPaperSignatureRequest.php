<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of recording an agreement signed on paper (docs/design.md AGR-2, AGR-7, AGR-8): the agreement,
 * the number of the version on the paper, which may be any of its versions, the day it was signed, the name
 * as it is written on the paper, and the guardian who signed it for a child. Whether the agreement, the
 * version and the guardian exist is the operation's to answer, with `unknownReference`.
 */
#[Describes('The key of the agreement signed.', field: 'agreementKey')]
#[Describes('The number of the version on the paper: any version of the agreement, the current one or an earlier one.', field: 'versionNumber')]
#[Describes('The day it was signed, in the organization\'s time zone: today or earlier.', field: 'signedOn', checkedBeyondRules: true)]
#[Describes('The name as it is written on the paper, by the person or their guardian. One line that holds at least one letter, of any script.', field: 'nameAsSigned', checkedBeyondRules: true)]
#[Describes('The guardian on record who signed it for a person under 18; null or left out where the person signed it.', field: 'guardianPersonId')]
final class RecordPaperSignatureRequest extends ApiRequest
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
            'signedOn' => ['required', 'string', AgreementFields::DAY_FORMAT],
            'nameAsSigned' => ['required', 'string', 'min:1', AgreementFields::ONE_LINE, AgreementFields::NAME_MAX],
            'guardianPersonId' => ['sometimes', 'nullable', 'string', AgreementFields::ID_PATTERN],
        ];
    }

    /**
     * The checks the rules cannot state: a name as signed holds a letter, of any script, and is one line;
     * and a paper is signed today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'nameAsSigned' => function (Validator $validator): void {
                $value = $this->input('nameAsSigned');
                $problem = is_string($value) ? AgreementFields::nameAsSignedProblem($value) : null;
                if ($problem !== null) {
                    $validator->errors()->add('nameAsSigned', $problem);
                }
            },
            'signedOn' => function (Validator $validator) use ($days): void {
                if (! $validator->errors()->has('signedOn') && (string) $this->input('signedOn') > $days->today()) {
                    $validator->errors()->add('signedOn', 'A paper is signed today or earlier.');
                }
            },
        ];
    }

    /**
     * The agreement's key.
     */
    public function agreementKey(): string
    {
        return (string) $this->validated('agreementKey');
    }

    /**
     * The number of the version on the paper.
     */
    public function versionNumber(): int
    {
        return (int) $this->validated('versionNumber');
    }

    /**
     * The day it was signed, `Y-m-d`.
     */
    public function signedOn(): string
    {
        return (string) $this->validated('signedOn');
    }

    /**
     * The name as written on the paper.
     */
    public function nameAsSigned(): string
    {
        return (string) $this->validated('nameAsSigned');
    }

    /**
     * The public id of the guardian who signed it, or null where the person did.
     */
    public function guardianPersonId(): ?string
    {
        $id = $this->validated('guardianPersonId');

        return is_string($id) ? $id : null;
    }
}
