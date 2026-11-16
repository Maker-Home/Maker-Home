<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Services\SignInPages\Passwords;

/**
 * The security page's form that changes a password (docs/design.md SEC-20, SEC-59): the password in use,
 * which is the reauthentication the change asks for unless an emailed link gave it, and the new one twice.
 */
final class ChangePasswordRequest extends PageRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'currentPassword' => ['sometimes', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            'passwordAgain' => ['required', 'string', 'same:password'],
        ];
    }

    /**
     * The password in use, as typed; empty when the form sent none, after an emailed link proved the change.
     */
    public function currentPassword(): string
    {
        return $this->text('currentPassword');
    }

    /**
     * The new password.
     */
    public function password(): string
    {
        return $this->text('password');
    }
}
