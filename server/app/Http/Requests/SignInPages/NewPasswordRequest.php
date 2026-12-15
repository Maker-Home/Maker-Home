<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Services\SignInPages\Passwords;

/**
 * The form that chooses a password (docs/design.md SEC-20): the password, and the same again. How long
 * it must be is the person's, so it is checked by {@see Passwords} once the person is known.
 */
final class NewPasswordRequest extends PageRequest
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
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            'passwordAgain' => ['required', 'string', 'same:password'],
            ...self::challengeRules(),
        ];
    }

    /**
     * The password chosen.
     */
    public function password(): string
    {
        return $this->text('password');
    }
}
