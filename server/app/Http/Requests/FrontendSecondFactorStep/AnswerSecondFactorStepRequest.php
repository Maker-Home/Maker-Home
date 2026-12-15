<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSecondFactorStep;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\SecondFactorStepType;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of answering the step after the first factor (docs/design.md SEC-2, API-13, LOG-3): which
 * step, the way the person answers with, which is one of the second factor's, and the answer, which is a
 * secret: the code as the person typed it, or the browser's answer to the passkey challenge the step
 * began with, as JSON.
 */
#[Describes('Which step is answered: the one a sign-in waits at, or the one a set-up or reset link waits at.', field: 'step')]
#[Describes('The way the person answers with, one of those the step offered: a way of the second factor, never a password or an emailed link.', field: 'way', checkedBeyondRules: true)]
#[Describes('The code as the person typed it, or the browser\'s answer to the passkey challenge the step began with, as JSON.', field: 'answer')]
#[SecretInput('answer')]
#[Example(['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '123456'])]
#[Describes('The answer to the challenge readSignInChallenge gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
final class AnswerSecondFactorStepRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'step' => ['required', Rule::enum(SecondFactorStepType::class)],
            'way' => ['required', Rule::enum(AuthenticationWay::class)],
            'answer' => ['required', 'string', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH],
            'challengeAnswer' => ['sometimes', 'string', 'max:'.SentChallengeAnswer::MAX_LENGTH],
        ];
    }

    /**
     * The check the rules cannot state: the way is one of the second factor's.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'way' => function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && self::secondFactorWay((string) $this->input('way')) === null) {
                    $validator->errors()->add('way', 'This step is answered with a second factor: a code from an authenticator app, a recovery code, or a passkey or security key.');
                }
            },
        ];
    }

    /**
     * Which step.
     */
    public function step(): SecondFactorStepType
    {
        return SecondFactorStepType::from((string) $this->validated('step'));
    }

    /**
     * The way the person answers with, as the second factor's check names it.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function way(): SecondFactorType
    {
        return self::secondFactorWay((string) $this->validated('way')) ?? throw new \LogicException('The way is read once the input has been checked.');
    }

    /**
     * The answer, as it was sent.
     */
    public function answer(): string
    {
        return (string) $this->validated('answer');
    }

    /**
     * The second factor's way a way of proving names; null for one that is not the second factor's.
     *
     * @param  string  $way  The way as it was sent.
     */
    private static function secondFactorWay(string $way): ?SecondFactorType
    {
        return SecondFactorType::tryFrom(AuthenticationWay::tryFrom($way)->value ?? '');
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
