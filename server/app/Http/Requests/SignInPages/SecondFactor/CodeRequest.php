<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages\SecondFactor;

use App\Http\Requests\SignInPages\PageRequest;

/**
 * The form of a code given as a second factor (docs/design.md SEC-2): a code from an authenticator app,
 * or a recovery code.
 */
final class CodeRequest extends PageRequest
{
    /** The longest code taken; a recovery code typed with spaces is well within it. */
    private const int GREATEST_LENGTH = 64;

    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:'.self::GREATEST_LENGTH], ...self::challengeRules()];
    }

    /**
     * The code as typed.
     */
    public function code(): string
    {
        return $this->text('code');
    }
}
