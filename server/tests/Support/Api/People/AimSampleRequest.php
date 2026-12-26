<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InputDefault;

/**
 * The input of a call aimed at a sample, for the limit by target: a code of one spelling, a type that
 * may be left out and is then taken to be `plain`, and an address a person typed.
 */
#[InputDefault('type', 'plain')]
#[Describes('The type of the sample: `plain`, the usual one, or `special`.', field: 'type')]
final class AimSampleRequest extends ApiRequest
{
    /**
     * The three fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{4,40}$/'],
            'type' => ['sometimes', 'string', 'in:plain,special'],
            'address' => ['required', 'string', 'max:200'],
        ];
    }
}
