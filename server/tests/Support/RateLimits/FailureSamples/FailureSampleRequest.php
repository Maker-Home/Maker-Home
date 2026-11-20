<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Http\Requests\ApiRequest;

/**
 * The input of the failure sample: one word, required.
 */
final class FailureSampleRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['word' => ['required', 'string', 'max:100']];
    }
}
