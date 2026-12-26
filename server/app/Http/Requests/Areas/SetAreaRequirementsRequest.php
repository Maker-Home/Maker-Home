<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Http\Requests\Requirements\RequirementFields;
use App\Services\Access\PlaceRequirements;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use Illuminate\Validation\Validator;

/**
 * The input of setting what an area requires (CERT-2, ACC-30): the certifications attached to it,
 * whole, each saying whether the area marks it as required, and, where it is sent, its list of requirements,
 * whole, checked by the rules every holder's list keeps, with no credential.
 */
#[Describes('The certifications attached to the area, each once by its id, `certificationId`, ten at most; the list sent replaces the one before. A person who holds one, or one attached to a tool or an area inside it, may come in. `required` is true where the area marks it as required: then nobody enters the area, or uses anything inside it, without it, whatever else they hold; it is meant for the building. A certification not found or deleted is refused with unknownReference.', field: 'certifications', checkedBeyondRules: true)]
#[Describes('What a person must have to be in the area or to use anything inside it, whole, in the order shown, up to 25: an agreement signed, or an ID check on record. The areas inside it ask the same. Each agreement is named once and the ID check once; a credential is refused with invalidArgument. Left out, it is unchanged. Empty for none.', field: 'requirements', checkedBeyondRules: true)]
#[Describes(RequirementFields::TYPE_WORDS, field: 'requirements.*.type')]
#[Describes(RequirementFields::DOCUMENT_WORDS, field: 'requirements.*.documentId', checkedBeyondRules: true)]
#[Describes(RequirementFields::ACCEPTS_WORDS, field: 'requirements.*.accepts', checkedBeyondRules: true)]
#[NamedInput('requirements.*', RequirementFields::SCHEMA)]
#[Example(['certifications' => [['certificationId' => 'Sample0C', 'required' => true]], 'requirements' => [['type' => 'agreement', 'documentId' => 'Sample0A'], ['type' => 'identityCheck']]])]
#[Describes('The certification.', field: 'certifications.*.certificationId')]
#[Describes('Whether it is asked of everyone who comes in; false for one attached to the area, any of which counts.', field: 'certifications.*.required')]
final class SetAreaRequirementsRequest extends ApiRequest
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
            'certifications' => ['present', 'list', 'max:'.PlaceRequirements::MOST],
            'certifications.*' => ['array:certificationId,required'],
            'certifications.*.certificationId' => ['required', 'string', PlaceFields::ID_PATTERN],
            'certifications.*.required' => ['required', 'boolean:strict'],
            ...RequirementFields::rules(),
        ];
    }

    /**
     * The checks the rules cannot state: each certification is named once, and the list of requirements,
     * which lists no credential.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $lines = $this->input('certifications');

        return ['certifications' => static function (Validator $validator) use ($lines): void {
            $ids = is_array($lines) ? array_map(static fn (mixed $line): mixed => is_array($line) ? ($line['certificationId'] ?? null) : null, $lines) : [];
            if (count($ids) !== count(array_unique(array_map('serialize', $ids)))) {
                $validator->errors()->add('certifications', 'Each certification is named once.');
            }
        }, ...RequirementFields::after($this, false)];
    }

    /**
     * The list of requirements sent, whole, in order; null where it is not sent.
     *
     * @return ?list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>
     */
    public function requirements(): ?array
    {
        return RequirementFields::requirements($this);
    }

    /**
     * The certifications, in the order sent.
     *
     * @return list<array{certificationId: string, required: bool}>
     */
    public function certifications(): array
    {
        $lines = $this->validated('certifications');
        $certifications = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line)) {
                $certifications[] = ['certificationId' => (string) ($line['certificationId'] ?? ''), 'required' => ($line['required'] ?? false) === true];
            }
        }

        return $certifications;
    }
}
