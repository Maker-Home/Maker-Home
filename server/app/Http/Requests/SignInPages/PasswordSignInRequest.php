<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Services\SignInPages\Passwords;

/**
 * The sign-in form (docs/design.md SEC-16, SEC-20): an address and a password, offered to every
 * address alike.
 */
final class PasswordSignInRequest extends PageRequest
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
            'address' => ['required', 'string', 'max:320'],
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            ...self::challengeRules(),
        ];
    }

    /**
     * The address typed.
     */
    public function address(): string
    {
        return trim($this->text('address'));
    }

    /**
     * The password typed.
     */
    public function password(): string
    {
        return $this->text('password');
    }
}
