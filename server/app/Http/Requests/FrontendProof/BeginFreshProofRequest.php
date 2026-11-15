<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendProof;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\SignIn\RequestFreshProofRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of beginning a fresh proof in a first-party frontend's dialog (docs/design.md SEC-59, API-13):
 * the operation and the record it is for, as that operation's path parameters by name, each of the
 * characters an id or a key has, so the dialog never shows a sentence a caller wrote beside the action.
 * Whether the operation asks for a proof is the operation's to answer.
 */
#[Describes('The operationId of the operation the proof is for.', field: 'operationId')]
#[Describes('The record the proof is for, as the path parameters of that operation, by name. Empty where the operation has none.', field: 'pathParameters')]
#[Example(['operationId' => 'makePersonalToken', 'pathParameters' => ['personId' => 'h4Tq9ZsLw2RxK7nVb5McJp']])]
final class BeginFreshProofRequest extends ApiRequest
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
            'operationId' => ['required', 'string', 'max:80', 'regex:/^[a-z][A-Za-z0-9]*$/'],
            'pathParameters' => ['present', 'array'],
            'pathParameters.*' => ['string', 'max:128', RequestFreshProofRequest::PATH_PARAMETER_VALUE],
        ];
    }

    /**
     * The operation the proof is for.
     */
    public function operationId(): string
    {
        return (string) $this->validated('operationId');
    }

    /**
     * That operation's path parameters, by name.
     *
     * @return array<string, string>
     */
    public function pathParameters(): array
    {
        $given = $this->validated('pathParameters');
        $parameters = [];
        foreach (is_array($given) ? $given : [] as $name => $value) {
            $parameters[(string) $name] = (string) $value;
        }

        return $parameters;
    }
}
