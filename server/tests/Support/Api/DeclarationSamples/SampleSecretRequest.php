<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of the declaration samples that take a secret: a password, declared a secret input.
 */
#[SecretInput('password')]
#[Describes('The sample secret.', field: 'password')]
#[Example(['password' => 'sample-password'])]
final class SampleSecretRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['password' => ['required', 'string', 'max:200']];
    }
}
