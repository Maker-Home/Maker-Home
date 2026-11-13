<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Services\SignInPages\Passwords;

/**
 * The security page's form that changes the sign-in address (docs/design.md MEM-21, SEC-59): the password
 * in use, which is the fresh proof the change asks for, and the new address, which must confirm it.
 */
final class ChangeSignInAddressRequest extends PageRequest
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
            'currentPassword' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            'address' => ['required', 'string', 'email', 'max:320'],
        ];
    }

    /**
     * The password in use.
     */
    public function currentPassword(): string
    {
        return $this->text('currentPassword');
    }

    /**
     * The new address.
     */
    public function address(): string
    {
        return trim($this->text('address'));
    }
}
