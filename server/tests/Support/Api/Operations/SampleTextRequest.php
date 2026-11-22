<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use App\Http\Requests\ApiRequest;

/**
 * The input of taking a sample text: a string as long as the request's size limit lets it be, and a short
 * note beside it that may be left out.
 */
final class SampleTextRequest extends ApiRequest
{
    /**
     * The two fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['text' => ['required', 'string'], 'note' => ['sometimes', 'string', 'max:100']];
    }

    /**
     * The text.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }
}
