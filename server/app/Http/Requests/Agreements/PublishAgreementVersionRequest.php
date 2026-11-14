<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of publishing a new version of an agreement (docs/design.md AGR-1): its exact text.
 */
#[Describes('The exact text of the new version, which takes effect at once and is never changed.', field: 'text')]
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
     * The text.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }
}
