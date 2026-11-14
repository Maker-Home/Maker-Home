<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendPasskeys;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of registering a passkey or security key through a first-party frontend (docs/design.md
 * SEC-2, D170): what the person calls it, and the public-key credential their browser made for the
 * options `beginPasskeySetUp` gave, as the JSON the browser's WebAuthn call answers. The answer is a
 * secret input: it is never logged, kept or repeated back.
 */
#[Describes('What the person calls the passkey or security key, to tell it from others.', field: 'name')]
#[Describes('The public-key credential the browser made for the options of the set-up waiting in this browser, as the JSON its WebAuthn call answers.', field: 'answer')]
#[SecretInput('answer')]
#[Example(['name' => 'Phone', 'answer' => '{"id":"credentialId","rawId":"credentialId","type":"public-key","response":{"clientDataJSON":"clientData","attestationObject":"attestation"}}'])]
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
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'answer' => ['required', 'string', 'min:1', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH],
        ];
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
