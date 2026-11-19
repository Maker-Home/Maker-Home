<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\PresentedCredentialInput;

/**
 * The input of finding a person by a scan of their badge (docs/design.md MEM-22, ACC-5): the text a
 * scanner read, a secret taken exactly as sent.
 */
#[Describes('The text a scanner read from the person\'s badge, on their phone. It is used once.', field: 'code')]
#[PresentedCredentialInput('code')]
final class IdentifyPersonRequest extends ApiRequest
{
    /** The most characters a scanned code may have. */
    public const int LONGEST_CODE = 2000;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'min:1', 'max:'.self::LONGEST_CODE]];
    }

    /**
     * The code as it was scanned, a secret.
     */
    public function code(): string
    {
        $value = $this->validated('code');

        return is_string($value) ? $value : '';
    }
}
