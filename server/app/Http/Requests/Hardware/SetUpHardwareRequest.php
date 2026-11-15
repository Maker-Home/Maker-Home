<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PresentedCredentialInput;

/**
 * The input of handing in a set-up code (docs/design.md R586, LOG-3): the code, a secret, taken exactly as
 * sent. Only the exact form of a code is one; any other text of the right length is answered as a code
 * nobody was given, never refused as a fault of the input.
 */
#[Describes('The set-up code exactly as it was shown or scanned: mhs_ and 12 characters of 2 to 9 and the upper-case letters but I, L, O and U. Nothing is changed in it: a code in any other form is answered as a code nobody was given.', field: 'code')]
#[Example(['code' => 'mhs_7KQ2XW9MPA4T'])]
#[PresentedCredentialInput('code')]
final class SetUpHardwareRequest extends ApiRequest
{
    /** The most characters a code may be sent with. */
    public const int LONGEST_CODE = 512;

    /**
     * The code.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'min:1', 'max:'.self::LONGEST_CODE],
        ];
    }

    /**
     * The code as it was sent, a secret.
     */
    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
