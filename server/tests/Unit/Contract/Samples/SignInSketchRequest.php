<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The body of signing in to a sketch: an address, a password that is a secret, a code that is a secret
 * and may be null, and an answer whose response inside it is a secret.
 */
#[SecretInput('password')]
#[SecretInput('code')]
#[SecretInput('answer.response')]
#[Describes('Where the person is written to.', field: 'address')]
#[Describes('The password typed.', field: 'password')]
#[Describes('The code of a second step; null where none was asked.', field: 'code')]
#[Describes('The answer to a question asked at sign-in.', field: 'answer')]
#[Describes('What was answered.', field: 'answer.response')]
#[Describes('The type of question answered.', field: 'answer.type')]
#[Example(['address' => 'sample@example.org', 'password' => 'sample-password', 'code' => null])]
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
            'answer.type' => ['sometimes', 'string', 'max:20'],
        ];
    }
}
