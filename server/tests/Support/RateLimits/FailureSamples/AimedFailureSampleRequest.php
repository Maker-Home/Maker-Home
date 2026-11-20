<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Http\Requests\ApiRequest;

/**
 * The input of the aimed failure sample: the number of the account it is aimed at, which its limit is
 * also counted by.
 */
final class AimedFailureSampleRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['account' => ['required', 'integer:strict']];
    }
}
