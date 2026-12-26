<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSecondFactorAgain;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Services\SignInPages\Passwords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of giving the second factor again on a first-party frontend (SEC-21, SEC-2): the way
 * the person answers and the answer. The answer is a secret.
 *
 * Beyond the rules, a password is held to a password's greatest length.
 */
#[Example(['way' => 'authenticatorCode', 'answer' => '492817'])]
#[SecretInput('answer')]
#[Describes('The way the person answers, one of the `ways` the step was begun with. A link is not a way here.', field: 'way')]
#[Describes('The code from the authenticator app as typed, a recovery code as typed, the browser\'s answer to the passkey challenge as JSON, or the person\'s password on a development machine. A password is at most 1000 characters.', field: 'answer', checkedBeyondRules: true)]
final class GiveSecondFactorAgainRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'way' => ['required', Rule::enum(AuthenticationWay::class)->except([AuthenticationWay::EmailedLink])],
            'answer' => ['required', 'string', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH],
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'answer' => function (Validator $validator): void {
                $answer = $this->input('answer');
                if ($validator->errors()->isEmpty() && $this->input('way') === AuthenticationWay::Password->value && is_string($answer) && mb_strlen($answer) > Passwords::GREATEST_LENGTH) {
                    $validator->errors()->add('answer', 'A password is at most '.Passwords::GREATEST_LENGTH.' characters.');
                }
            },
        ];
    }

    /**
     * The way the person answers.
     */
    public function way(): AuthenticationWay
    {
        return AuthenticationWay::from((string) $this->validated('way'));
    }

    /**
     * The answer as it was sent.
     */
    public function answer(): string
    {
        return (string) $this->validated('answer');
    }
}
