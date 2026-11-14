<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of publishing a new version of an agreement (docs/design.md AGR-1): its exact text.
 */
#[Describes('The exact text of the new version, which takes effect at once and is never changed. It holds more than white space.', field: 'text', checkedBeyondRules: true)]
#[Example(['text' => 'The new text of the waiver.'])]
final class PublishAgreementVersionRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'min:1', AgreementFields::TEXT_MAX]];
    }

    /**
     * The check the rules cannot state: the text holds more than white space, so a blank text is never
     * published and kept for good.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['text' => function (Validator $validator): void {
            $value = $this->input('text');
            $problem = is_string($value) ? AgreementFields::textProblem($value) : null;
            if ($problem !== null) {
                $validator->errors()->add('text', $problem);
            }
        }];
    }

    /**
     * The text.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }
}
