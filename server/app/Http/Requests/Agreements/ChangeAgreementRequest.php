<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\ApiRequest;
use App\Support\Agreements\AgreementChange;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;

/**
 * The input of changing an agreement (docs/design.md AGR-1, AGR-3, MEM-6): its name, whether it holds
 * memberships and how long a signature counts. Its key and its text never change: a change of wording is
 * a new version. Only the fields sent are changed, and a change that sends none is refused.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('Its name, as a person reads it.', field: 'name')]
#[Describes('True to hold a membership whose cover begins from tomorrow, in the organization\'s days, at pending until this is signed; false to hold none. Already true, it keeps the day it holds them from. False gives that day up: the hold keeps no history, so switched on again it holds only covers that begin after that, and everyone it held before is free of it for good, a day in the past read again included.', field: 'holdsMemberships')]
#[Describes('Whole days a signature counts; null for signatures that never run out.', field: 'signatureLifetimeDays')]
final class ChangeAgreementRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', AgreementFields::NAME_MAX],
            'holdsMemberships' => ['sometimes', 'boolean:strict'],
            'signatureLifetimeDays' => ['sometimes', 'nullable', 'integer:strict', 'min:1', AgreementFields::LIFETIME_MAX],
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): AgreementChange
    {
        $name = $this->validated('name');
        $holds = $this->validated('holdsMemberships');
        $lifetime = $this->validated('signatureLifetimeDays');

        return new AgreementChange(
            is_string($name) ? $name : null,
            is_bool($holds) ? $holds : null,
            array_key_exists('signatureLifetimeDays', $this->validated()),
            is_int($lifetime) ? $lifetime : null,
        );
    }
}
