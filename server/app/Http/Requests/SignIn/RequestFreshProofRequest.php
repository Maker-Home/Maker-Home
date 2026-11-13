<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;

/**
 * The input of asking for a fresh proof (docs/design.md SEC-59, API-13): the operation and the record it
 * is for, as that operation's path parameters by name, where to send the browser back, and the client's
 * value to send back with it. Whether the operation asks for a proof, and whether the address is the
 * client's, are the operation's to answer.
 */
final class RequestFreshProofRequest extends ApiRequest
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
            'pathParameters.*' => ['string', 'max:128'],
            'returnAddress' => ['required', 'string', 'url', 'max:2000'],
            'state' => ['required', 'string', 'min:16', 'max:256'],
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

    /**
     * Where to send the browser back.
     */
    public function returnAddress(): string
    {
        return (string) $this->validated('returnAddress');
    }

    /**
     * The client's value.
     */
    public function state(): string
    {
        return (string) $this->validated('state');
    }
}
