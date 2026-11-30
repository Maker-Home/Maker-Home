<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendPasskeys;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Contract\SecretInput;

/**
 * The input of registering a passkey or security key through a first-party frontend (docs/design.md
 * SEC-2, D170): the set-up it is for, what the person calls it, and the public-key credential their browser made for the
 * options `beginPasskeySetUp` gave, as the JSON the browser's WebAuthn call answers. The answer is a
 * secret input: it is never logged, kept or repeated back.
 */
#[Describes('The id beginPasskeySetUp answered for the set-up waiting in this browser. A set-up begun again since replaces this one, which is then not found, and its options are left for the newer one.', field: 'setUpId')]
#[Describes('What the person calls the passkey or security key, to tell it from others.', field: 'name')]
#[Describes('The public-key credential the browser made for the options of the set-up waiting in this browser, as the JSON its WebAuthn call answers.', field: 'answer')]
#[SecretInput('answer')]
#[Example(['setUpId' => '9f2c4e7a1b3d5f60718293a4b5c6d7e8', 'name' => 'Phone', 'answer' => '{"id":"credentialId","rawId":"credentialId","type":"public-key","response":{"clientDataJSON":"clientData","attestationObject":"attestation"}}'])]
#[NotARecord('setUpId', 'The id of a set-up in progress, which the set-up\'s own code reads, and no record.')]
final class RegisterPasskeyRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'answer' => ['required', 'string', 'min:1', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH],
        ];
    }

    /**
     * The set-up the answer is for.
     */
    public function setUpId(): string
    {
        return (string) $this->validated('setUpId');
    }

    /**
     * What the person calls it.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The browser's credential, as JSON.
     */
    public function answer(): string
    {
        return (string) $this->validated('answer');
    }
}
