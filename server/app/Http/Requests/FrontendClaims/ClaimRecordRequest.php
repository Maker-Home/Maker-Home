<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendClaims;

use App\Http\Requests\ApiRequest;
use App\Services\SignInPages\Passwords;
use App\Support\Contract\Describes;
use App\Support\Contract\SecretInput;

/**
 * The input of claiming a record from the claim's link a browser opened (docs/design.md MIG-4, SEC-20):
 * the first password. How long it must be is the person's, so it is checked by {@see Passwords} once the
 * link names the person, and answered `malformed` naming `password`.
 */
#[SecretInput('password')]
#[Describes('The first password. Its least length is the one opening the link answers.', field: 'password')]
final class ClaimRecordRequest extends ApiRequest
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
