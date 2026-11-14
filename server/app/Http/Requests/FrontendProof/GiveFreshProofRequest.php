<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendProof;

use App\Enums\FrontendSignIn\ProofWay;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;
use Illuminate\Validation\Rule;

/**
 * The input of giving a fresh proof in a first-party frontend's dialog (docs/design.md SEC-59, SEC-2):
 * the way, the answer, and the password in use where the proof asks it. An emailed link is not a way
 * here: its proof is given by pressing the link.
 */
#[Describes('How the person answers: one of the ways beginning the proof offered, but the emailed link, which is given by pressing it.', field: 'way')]
#[Describes('The password, a code from an authenticator app or a recovery code as typed, or the browser\'s answer to the passkey challenge as JSON.', field: 'answer')]
#[Describes('The password the person uses now, where beginning the proof said it is asked as well. Checked before the way.', field: 'passwordInUse')]
#[SecretInput('answer')]
#[SecretInput('passwordInUse')]
#[Example(['way' => 'authenticatorCode', 'answer' => '123456'])]
final class GiveFreshProofRequest extends ApiRequest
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
            'way' => ['required', Rule::enum(ProofWay::class)->except([ProofWay::EmailedLink])],
            'answer' => ['required', 'string', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH],
            'passwordInUse' => ['sometimes', 'string', 'max:1000'],
        ];
    }

    /**
     * The way.
     */
    public function way(): ProofWay
    {
        return ProofWay::from((string) $this->validated('way'));
    }

    /**
     * The second factor the way is, or null for the password.
     */
    public function secondFactor(): ?SecondFactorKind
    {
        return SecondFactorKind::tryFrom($this->way()->value);
    }

    /**
     * The answer as sent.
     */
    public function answer(): string
    {
        return (string) $this->validated('answer');
    }

    /**
     * The password in use as typed; empty where none was sent.
     */
    public function passwordInUse(): string
    {
        return (string) $this->validated('passwordInUse', '');
    }
}
