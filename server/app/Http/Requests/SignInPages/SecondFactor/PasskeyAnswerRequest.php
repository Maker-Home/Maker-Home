<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages\SecondFactor;

use App\Http\Requests\SignInPages\PageRequest;

/**
 * The form a passkey's answer to a challenge comes back in (docs/design.md SEC-2, D117): the browser's
 * public-key credential, as JSON, which the pages' script puts in the form.
 */
final class PasskeyAnswerRequest extends PageRequest
{
    /** The longest answer taken. */
    public const int GREATEST_LENGTH = 16384;

    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['answer' => ['required', 'string', 'max:'.self::GREATEST_LENGTH], ...self::challengeRules()];
    }

    /**
     * The browser's credential, as JSON.
     */
    public function answer(): string
    {
        return $this->text('answer');
    }
}
