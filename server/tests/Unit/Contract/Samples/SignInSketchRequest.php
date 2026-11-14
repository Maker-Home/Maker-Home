<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\SecretInput;

/**
 * The body of signing in to a sketch: an address, a password that is a secret, a code that is a secret
 * and may be null, and an answer whose response inside it is a secret.
 */
#[SecretInput('password')]
#[SecretInput('code')]
#[SecretInput('answer.response')]
final class SignInSketchRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'address' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'max:200'],
            'code' => ['present', 'nullable', 'string', 'max:20'],
            'answer' => ['sometimes', 'array', 'min:1'],
            'answer.response' => ['required_with:answer', 'string', 'max:2000'],
            'answer.kind' => ['sometimes', 'string', 'max:20'],
        ];
    }
}
