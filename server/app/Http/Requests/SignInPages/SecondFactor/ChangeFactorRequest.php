<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages\SecondFactor;

use App\Http\Requests\SignInPages\PageRequest;
use App\Services\SignInPages\Passwords;

/**
 * The form of a change to a person's second factors (docs/design.md SEC-59): setting one up, removing
 * one, or making new recovery codes. A person who has no second factor proves the change with the
 * password in use, which the form sends; one who has a second factor gives it on the step's page
 * instead, and sends no password.
 */
final class ChangeFactorRequest extends PageRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['currentPassword' => ['sometimes', 'string', 'max:'.Passwords::GREATEST_LENGTH]];
    }

    /**
     * The password in use, as typed; empty when the form sent none.
     */
    public function currentPassword(): string
    {
        return $this->text('currentPassword');
    }
}
