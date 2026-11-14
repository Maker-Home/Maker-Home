<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSecondFactorStep;

use App\Enums\FrontendSignIn\SecondFactorStepKind;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of beginning the step after the first factor (docs/design.md SEC-2, API-13): which step, the
 * one a sign-in waits at once its password was right, or the one a set-up or reset link waits at once it
 * was pressed.
 */
#[Describes('Which step: the one a sign-in waits at, or the one a set-up or reset link waits at.', field: 'step')]
#[Example(['step' => 'signIn'])]
final class BeginSecondFactorStepRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['step' => ['required', Rule::enum(SecondFactorStepKind::class)]];
    }

    /**
     * Which step.
     */
    public function step(): SecondFactorStepKind
    {
        return SecondFactorStepKind::from((string) $this->validated('step'));
    }
}
