<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Enums\Access\AccessAction;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PresentedCredentialInput;
use Illuminate\Validation\Rule;

/**
 * The input of the access check (docs/design.md ACC-8, API-11, LOG-3): the credential as it was scanned,
 * and what the caller is doing. The credential is a secret, taken exactly as sent: any text of the right
 * length is a credential to decide on, and never a fault of the input, but for one of spaces alone, which
 * the API refuses as blank in every field.
 */
#[Describes('Exactly what was scanned, with the line ending stripped and nothing else changed. Any text is taken but one of spaces alone: a scan that is no code is answered as a code not known, never refused.', field: 'credential')]
#[Describes('What the caller is doing: start, a credential was scanned and the caller acts on the answer. Every start is recorded.', field: 'action')]
#[Example(['credential' => 'sample-scanned-code', 'action' => 'start'])]
#[PresentedCredentialInput('credential')]
final class CheckAccessRequest extends ApiRequest
{
    /** The most characters a credential may have. */
    public const int LONGEST_CREDENTIAL = 512;

    /**
     * The credential and the action.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'credential' => ['required', 'string', 'min:1', 'max:'.self::LONGEST_CREDENTIAL],
            'action' => ['required', Rule::enum(AccessAction::class)],
        ];
    }

    /**
     * The credential as it was scanned, a secret.
     */
    public function credential(): string
    {
        return (string) $this->validated('credential');
    }
}
