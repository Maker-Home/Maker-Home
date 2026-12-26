<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;

/**
 * The input of finishing a plugin's connection by OAuth (INT-17): what the company sent
 * back to the return address, as it came.
 */
#[Example(['state' => 'q8Zr2mX7kP5wR8tB', 'code' => 'ac_sample_8812', 'fields' => ['realmId' => '4620816365']])]
#[Describes('The state the company sent back, as it came.', field: 'state')]
#[Describes('The code of one use the company sent back, as it came.', field: 'code')]
#[Describes('The other fields the company sent back, by name, each as it came, such as the id of the company account access was granted to.', field: 'fields')]
#[NotARecord('fields', 'The fields are the company\'s own, such as its id for the account access was granted to, and name no record here.')]
final class FinishPluginConnectionRequest extends ApiRequest
{
    /**
     * The rules of the fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'state' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:2000'],
            'fields' => ['sometimes', 'array', 'max:10'],
            'fields.*' => ['string', 'max:500'],
        ];
    }

    /** The state. */
    public function state(): string
    {
        return (string) $this->validated('state');
    }

    /** The code. */
    public function code(): string
    {
        return (string) $this->validated('code');
    }

    /**
     * The other fields, by name.
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        $fields = [];
        $sent = $this->validated('fields');
        foreach (is_array($sent) ? $sent : [] as $name => $value) {
            if (is_string($value)) {
                $fields[(string) $name] = $value;
            }
        }

        return $fields;
    }
}
