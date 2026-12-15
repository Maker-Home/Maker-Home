<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

/**
 * A form that asks for an address to send a link to (docs/design.md SEC-16, SEC-20): a sign-in link or a
 * reset link. Any email address is taken, on file or not.
 */
final class AddressRequest extends PageRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['address' => ['required', 'string', 'email', 'max:320'], ...self::challengeRules()];
    }

    /**
     * The address typed.
     */
    public function address(): string
    {
        return trim($this->text('address'));
    }
}
