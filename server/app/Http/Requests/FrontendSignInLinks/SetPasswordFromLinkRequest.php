<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignInLinks;

use App\Http\Requests\ApiRequest;
use App\Services\SignInPages\Passwords;
use App\Support\Contract\Describes;
use App\Support\Contract\SecretInput;

/**
 * The input of setting a new password from the reset link a browser opened (docs/design.md SEC-20,
 * SEC-21): the password chosen. How long it must be is the person's, so it is checked by
 * {@see Passwords} once the link names the person, and answered `malformed` naming `password`.
 */
#[SecretInput('password')]
#[Describes('The new password. Its least length is the person\'s, which opening the link answers.', field: 'password')]
final class SetPasswordFromLinkRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH]];
    }

    /**
     * The password chosen, as it was typed.
     */
    public function password(): string
    {
        return (string) $this->validated('password');
    }
}
