<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Registrations\CheckInRegistrationRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\PresentedCredentialInput;

/**
 * The input of a check-in tablet's signature request (docs/design.md HW-11, HW-12, AGR-6): the badge or the
 * class pass the person showed, a secret taken exactly as sent, and nothing else.
 */
#[Describes('The badge or the class pass the person showed, exactly as it was scanned with the line ending stripped. Any text is taken: a scan that is no code is answered credentialNotAccepted, never refused as malformed.', field: 'credential')]
#[PresentedCredentialInput('credential')]
final class CreateHardwareSignatureRequestRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['credential' => ['required', 'string', 'min:1', 'max:'.CheckInRegistrationRequest::LONGEST_CREDENTIAL]];
    }

    /**
     * The code as it was scanned, a secret.
     */
    public function credential(): string
    {
        $value = $this->validated('credential');

        return is_string($value) ? $value : '';
    }
}
