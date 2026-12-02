<?php

declare(strict_types=1);

namespace App\Http\Requests\TextConsents;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of a person's consent to texts (docs/design.md MSG-9): the number they agree to be texted at,
 * which is their own number for messages, confirmed as theirs, and the version of the wording they were
 * shown, which is the current one.
 */
#[Describes('The number the person agrees to be texted at, as written: it is their own number for messages, confirmed as theirs, and is compared by its digits.', field: 'phone')]
#[Describes('The version of the consent wording the person was shown, as readPersonTextConsent gives it: the current one.', field: 'wordingVersion')]
#[Example(['phone' => '+1 555 010 4477', 'wordingVersion' => '3f9a0c1d2b4e5f60'])]
final class GiveTextConsentRequest extends ApiRequest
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
            'phone' => ['required', 'string', 'min:1', 'max:40'],
            'wordingVersion' => ['required', 'string', 'regex:/^[0-9a-f]{16}$/'],
        ];
    }

    /**
     * The number, as sent.
     */
    public function phone(): string
    {
        return (string) $this->validated('phone');
    }

    /**
     * The version of the wording shown.
     */
    public function wordingVersion(): string
    {
        return (string) $this->validated('wordingVersion');
    }
}
