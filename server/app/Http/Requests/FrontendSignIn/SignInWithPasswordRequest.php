<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignIn;

use App\Http\Requests\ApiRequest;
use App\Services\SignInPages\Passwords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of signing a browser in with a password on a first-party frontend (docs/design.md API-13,
 * SEC-16, SEC-20): the address and the password a person typed, passed on as typed, for every address
 * alike. The password is a secret.
 */
#[SecretInput('password')]
#[Describes('The sign-in address the person typed. Its shape is not checked: on a developer\'s machine the sample admin signs in with a short name.', field: 'address')]
#[Describes('The password the person typed.', field: 'password')]
#[Example(['address' => 'someone@example.org', 'password' => 'a placeholder password'])]
final class SignInWithPasswordRequest extends ApiRequest
{
    /**
     * The fields, the same as the sign-in page's form takes.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'address' => ['required', 'string', 'max:320'],
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
        ];
    }

    /**
     * The address typed, trimmed.
     */
    public function address(): string
    {
        return trim((string) $this->validated('address'));
    }

    /**
     * The password typed.
     */
    public function password(): string
    {
        return (string) $this->validated('password');
    }
}
