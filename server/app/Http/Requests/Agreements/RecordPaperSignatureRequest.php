<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of recording an agreement signed on paper (AGR-2, AGR-7, AGR-8): the agreement,
 * the number of the version on the paper, which may be any of its versions, the day it was signed, and its
 * signatures. The person's own is the name as it is written on the paper. A person under 18 has a second
 * part, a parent or guardian's: their name as it is written there, and the guardian on record who signed,
 * where they are on record. Either part may be left out, so a form with one name comes across as the one
 * part it is, and at least one is given. Whether the agreement, the version and the guardian exist is the
 * operation's to answer, with `unknownReference`.
 */
#[Example(['documentId' => 'Jx4pS9mC', 'versionNumber' => 2, 'signedOn' => '2030-05-02', 'nameAsSigned' => 'Sample Q. Member'])]
#[Describes('The id of the document that must be signed, the agreement signed.', field: 'documentId')]
#[Describes('The number of the version on the paper: any version of the agreement, the current one or an earlier one.', field: 'versionNumber')]
#[Describes('The day it was signed, in the organization\'s time zone: today or earlier.', field: 'signedOn', checkedBeyondRules: true)]
#[Describes('The person\'s own name as it is written on the paper. One line that holds at least one letter, of any script. Required for a person 18 or older; for a person under 18 it may be left out where only a parent or guardian signed the paper, and then guardianNameAsSigned is given.', field: 'nameAsSigned', checkedBeyondRules: true)]
#[Describes('For a person under 18, the name of the parent or guardian as it is written on the paper. One line that holds at least one letter, of any script. Left out where the paper carries the person\'s own signature alone; refused for a person 18 or older.', field: 'guardianNameAsSigned', checkedBeyondRules: true)]
#[Describes('The guardian on record who signed it for a person under 18, given with guardianNameAsSigned; null or left out where the parent or guardian who signed is not on record, or nobody signed for the person.', field: 'guardianPersonId')]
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
            'documentId' => ['required', 'string', AgreementFields::DOCUMENT_ID_PATTERN],
            'versionNumber' => ['required', 'integer:strict', 'min:1'],
            'signedOn' => ['required', 'string', AgreementFields::DAY_FORMAT],
            'nameAsSigned' => ['sometimes', 'string', 'min:1', AgreementFields::ONE_LINE, AgreementFields::NAME_MAX],
            'guardianNameAsSigned' => ['sometimes', 'string', 'min:1', AgreementFields::ONE_LINE, AgreementFields::NAME_MAX],
            'guardianPersonId' => ['sometimes', 'nullable', 'string', AgreementFields::ID_PATTERN],
        ];
    }

    /**
     * The checks the rules cannot state: at least one name as signed is given, and a guardian on record
     * is given with their name as signed; each name as signed holds a letter, of any script, and is one
     * line; and a paper is signed today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        $named = function (string $field): \Closure {
            return function (Validator $validator) use ($field): void {
                $value = $this->input($field);
                $problem = is_string($value) ? AgreementFields::nameAsSignedProblem($value) : null;
                if ($problem !== null) {
                    $validator->errors()->add($field, $problem);
                }
            };
        };

        return [
            'nameAsSigned' => function (Validator $validator) use ($named): void {
                if (! $this->has('nameAsSigned') && ! $this->has('guardianNameAsSigned')) {
                    $validator->errors()->add('nameAsSigned', 'Give the name as signed on the paper.');
                }
                $named('nameAsSigned')($validator);
            },
            'guardianNameAsSigned' => function (Validator $validator) use ($named): void {
                if (is_string($this->input('guardianPersonId')) && ! $this->has('guardianNameAsSigned')) {
                    $validator->errors()->add('guardianNameAsSigned', 'Give the name the parent or guardian signed with.');
                }
                $named('guardianNameAsSigned')($validator);
            },
            'signedOn' => function (Validator $validator) use ($days): void {
                if (! $validator->errors()->has('signedOn') && (string) $this->input('signedOn') > $days->today()) {
                    $validator->errors()->add('signedOn', 'A paper is signed today or earlier.');
                }
            },
        ];
    }

    /**
     * The id of the document that must be signed.
     */
    public function documentId(): string
    {
        return (string) $this->validated('documentId');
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
     * The person's own name as written on the paper, or null where the paper carries only a parent or
     * guardian's signature.
     */
    public function nameAsSigned(): ?string
    {
        $name = $this->validated('nameAsSigned');

        return is_string($name) ? $name : null;
    }

    /**
     * The parent or guardian's name as written on the paper, or null where it carries none.
     */
    public function guardianNameAsSigned(): ?string
    {
        $name = $this->validated('guardianNameAsSigned');

        return is_string($name) ? $name : null;
    }

    /**
     * The public id of the guardian on record who signed it, or null where none on record did.
     */
    public function guardianPersonId(): ?string
    {
        $id = $this->validated('guardianPersonId');

        return is_string($id) ? $id : null;
    }
}
