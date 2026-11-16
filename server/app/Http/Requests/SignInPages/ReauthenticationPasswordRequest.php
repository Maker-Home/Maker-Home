<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Services\SignInPages\Passwords;

/**
 * The form of a reauthentication given with a password (docs/design.md SEC-59).
 */
final class ReauthenticationPasswordRequest extends PageRequest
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
     * The password typed.
     */
    public function password(): string
    {
        return $this->text('password');
    }
}
