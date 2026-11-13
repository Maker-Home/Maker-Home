<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages\SecondFactor;

use App\Http\Requests\SignInPages\PageRequest;

/**
 * The form that confirms a new authenticator app (docs/design.md SEC-2): what the person calls it, and
 * the first code the app made from the new secret.
 */
final class NewAuthenticatorRequest extends PageRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:100'], 'code' => ['required', 'string', 'max:64']];
    }

    /**
     * What the person calls it.
     */
    public function name(): string
    {
        return $this->text('name');
    }

    /**
     * The code as typed.
     */
    public function code(): string
    {
        return $this->text('code');
    }
}
