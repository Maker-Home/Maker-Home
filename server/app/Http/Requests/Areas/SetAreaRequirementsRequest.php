<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Services\Access\PlaceRequirements;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of setting what an area requires (docs/design.md CERT-2): the certifications attached to it,
 * whole, each saying whether the area marks it as required.
 */
#[Describes('The certifications attached to the area, each once by its id, `certificationId`, ten at most; the list sent replaces the one before. A person who holds one, or one attached to a tool or an area inside it, may come in. `required` is true where the area marks it as required: then nobody enters the area, or uses anything inside it, without it, whatever else they hold; it is meant for the building. A certification not found or deleted is refused with unknownReference.', field: 'certifications', checkedBeyondRules: true)]
#[Example(['certifications' => [['certificationId' => 'Sample0Certification00', 'required' => true]]])]
final class SetAreaRequirementsRequest extends ApiRequest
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
            'certifications' => ['present', 'list', 'max:'.PlaceRequirements::MOST],
            'certifications.*' => ['array:certificationId,required'],
            'certifications.*.certificationId' => ['required', 'string', PlaceFields::ID_PATTERN],
            'certifications.*.required' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: each certification is named once.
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
        }];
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
