<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of an answer to the code that confirms a phone number (docs/design.md SEC-14, MSG-9): the code
 * as the person typed it from the text, which is a secret.
 */
#[Describes('The six digits texted to the number, spaces allowed between them. Counted as an answer to the code before it is checked, and against the caller\'s address when it is wrong.', field: 'code')]
#[Example(['code' => '123456'])]
#[SecretInput('code')]
final class AnswerPhoneConfirmationRequest extends ApiRequest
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
            'code' => ['required', 'string', 'max:64'],
        ];
    }

    /**
     * The code as typed.
     */
    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
