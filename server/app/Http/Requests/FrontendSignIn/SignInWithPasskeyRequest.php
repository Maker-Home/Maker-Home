<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignIn;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of signing a browser in with a passkey alone on a first-party frontend (docs/design.md
 * SEC-70, API-13): the browser's answer to the challenge `beginPasskeySignIn` began, as JSON, passed on
 * as the browser gave it. It is a secret.
 */
#[SecretInput('answer')]
#[Describes('The browser\'s answer to the challenge beginPasskeySignIn began, its public-key credential as JSON.', field: 'answer')]
#[Example(['answer' => '{"id":"…","rawId":"…","type":"public-key","response":{}}'])]
final class SignInWithPasskeyRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['answer' => ['required', 'string', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH]];
    }

    /**
     * The answer, as it was sent.
     */
    public function answer(): string
    {
        return (string) $this->validated('answer');
    }
}
