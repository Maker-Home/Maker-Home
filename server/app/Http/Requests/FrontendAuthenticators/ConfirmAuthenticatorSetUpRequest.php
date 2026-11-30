<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendAuthenticators;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Contract\SecretInput;

/**
 * The input of confirming a new authenticator app (docs/design.md SEC-2): the set-up it is for, what the
 * person calls the app, and the first code the app made from the new secret, which is a secret.
 */
#[Describes('The id beginAuthenticatorSetUp answered for the set-up waiting in this browser. A set-up begun again since replaces this one, which is then not found.', field: 'setUpId')]
#[Describes('What the person calls the app, such as the phone it is on: 1 to 100 characters, spaces at either end left out.', field: 'name')]
#[Describes('The six digits the app shows now, spaces allowed between them. Counted as an answer to a second factor before it is checked.', field: 'code')]
#[Example(['setUpId' => '9f2c4e7a1b3d5f60718293a4b5c6d7e8', 'name' => 'Phone', 'code' => '123456'])]
#[SecretInput('code')]
#[NotARecord('setUpId', 'The id of a set-up in progress, which the set-up\'s own code reads, and no record.')]
final class ConfirmAuthenticatorSetUpRequest extends ApiRequest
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
            'setUpId' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:64'],
        ];
    }

    /**
     * The set-up the code is for.
     */
    public function setUpId(): string
    {
        return (string) $this->validated('setUpId');
    }

    /**
     * What the person calls the app.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The code as typed.
     */
    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
