<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignIn;

use App\Http\Requests\ApiRequest;
use App\Services\SignInPages\Passwords;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of signing a browser in with a password on a first-party frontend (docs/design.md API-13,
 * SEC-16, SEC-20): the address and the password a person typed, passed on as typed, for every address
 * alike. The password is a secret.
 */
#[SecretInput('password')]
#[Describes('The sign-in address the person typed. Its shape is not checked: on a developer\'s machine the sample admin signs in with a short name.', field: 'address')]
#[Describes('The password the person typed.', field: 'password')]
#[Example(['address' => 'someone@example.org', 'password' => 'a placeholder password'])]
#[Describes('The answer to the challenge readSignInChallenge gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
final class SignInWithPasswordRequest extends ApiRequest
{
    /**
     * The fields, the same as the sign-in page's form takes.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'address' => ['required', 'string', 'max:320'],
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            'challengeAnswer' => ['sometimes', 'string', 'max:'.SentChallengeAnswer::MAX_LENGTH],
        ];
    }

    /**
     * The address typed, trimmed.
     */
    public function address(): string
    {
        return trim((string) $this->validated('address'));
    }

    /**
     * The password typed.
     */
    public function password(): string
    {
        return (string) $this->validated('password');
    }

    /**
     * The answer to the challenge of signing in; null where none is sent.
     */
    public function challengeAnswer(): ?string
    {
        $value = $this->validated('challengeAnswer');

        return is_string($value) ? $value : null;
    }
}
