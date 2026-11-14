<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages\SecondFactor;

use App\Http\Requests\SignInPages\PageRequest;

/**
 * The form that registers a new passkey or security key (docs/design.md SEC-2, D117): what the person
 * calls it, and the browser's new public-key credential, as JSON, which the pages' script puts in the
 * form.
 */
final class NewPasskeyRequest extends PageRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['setUp' => ['required', 'string', 'max:64'], 'name' => ['required', 'string', 'max:100'], 'answer' => ['required', 'string', 'max:'.PasskeyAnswerRequest::GREATEST_LENGTH]];
    }

    /**
     * What the person calls it.
     */
    public function name(): string
    {
        return $this->text('name');
    }

    /**
     * The browser's credential, as JSON.
     */
    public function answer(): string
    {
        return $this->text('answer');
    }

    /**
     * The set-up the page was drawn for, as the page gave it.
     */
    public function setUpId(): string
    {
        return $this->text('setUp');
    }
}
