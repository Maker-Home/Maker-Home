<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Support\Agreements\NewAgreement;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of making an agreement (docs/design.md AGR-1, AGR-3, MEM-6): its key, its name, the exact text
 * of its first version, whether it holds memberships, and how long a signature counts.
 */
#[Describes('The key that names it in a path: a lower-case letter, then letters and digits. It never changes.', field: 'key')]
#[Describes('Its name, as a person reads it.', field: 'name')]
#[Describes('The exact text of its first version, which takes effect at once and is never changed.', field: 'text')]
#[Describes('True to hold, from today, a membership whose cover begins at pending until this is signed for the person it covers, where agreements hold memberships here at all.', field: 'holdsMemberships')]
#[InputDefault('holdsMemberships', false)]
#[Describes('Whole days a signature counts; left out or null for signatures that never run out.', field: 'signatureLifetimeDays')]
#[Example(['key' => 'liabilityWaiver', 'name' => 'Liability waiver', 'text' => 'The text of the waiver.', 'holdsMemberships' => true])]
final class CreateAgreementRequest extends ApiRequest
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
            'key' => ['required', 'string', AgreementFields::KEY_PATTERN],
            'name' => ['required', 'string', 'min:1', AgreementFields::NAME_MAX],
            'text' => ['required', 'string', 'min:1', AgreementFields::TEXT_MAX],
            'holdsMemberships' => ['sometimes', 'boolean:strict'],
            'signatureLifetimeDays' => ['sometimes', 'nullable', 'integer:strict', 'min:1', AgreementFields::LIFETIME_MAX],
        ];
    }

    /**
     * The agreement asked for.
     */
    public function agreement(): NewAgreement
    {
        $lifetime = $this->validated('signatureLifetimeDays');

        return new NewAgreement(
            (string) $this->validated('key'),
            (string) $this->validated('name'),
            (string) $this->validated('text'),
            $this->validated('holdsMemberships', InputDefault::of(self::class, 'holdsMemberships')) === true,
            is_int($lifetime) ? $lifetime : null,
        );
    }
}
