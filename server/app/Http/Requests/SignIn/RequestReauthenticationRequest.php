<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\CatalogueId;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;

/**
 * The input of asking for a reauthentication (SEC-59, API-13): the operation and the record it
 * is for, as that operation's path parameters by name, where to send the browser back, and the client's
 * value to send back with it. Whether the operation asks for a reauthentication, and whether the address is the
 * client's, are the operation's to answer.
 */
#[Example(['operationId' => 'changeRoleGrant', 'pathParameters' => ['roleGrantId' => 'Bs5kD8tL'], 'redirectUri' => 'https://frontend.example.org/admin/roles', 'state' => 'q8Zr2mX7kP5wR8tB'])]
#[Describes('The operationId of the operation the reauthentication is for.', field: 'operationId')]
#[Describes('The record the reauthentication is for, as the path parameters of that operation, by name. Empty where the operation has none.', field: 'pathParameters')]
#[Describes('Where the sign-in pages send the browser back. It must be one the client registered, exactly. The browser comes back with the `state`, and with `error=signInNeeded` and no reauthentication given when it was not signed in to the session that asked.', field: 'redirectUri')]
#[Describes('A random value of the client\'s, sent back with the browser.', field: 'state')]
#[CatalogueId('operationId')]
#[NotARecord('pathParameters', 'The path of the operation the reauthentication is for, whose own step resolves and judges its ids when it is called.')]
final class RequestReauthenticationRequest extends ApiRequest
{
    /**
     * What a path parameter's value may hold: the characters of an id or a key, and nothing a sentence
     * needs, since the reauthentication's page and its audit entry show a value no part describes as it was sent.
     */
    public const string PATH_PARAMETER_VALUE = 'regex:/^[A-Za-z0-9._-]+$/';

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
            'pathParameters.*' => ['string', 'max:128', self::PATH_PARAMETER_VALUE],
            'redirectUri' => ['required', 'string', 'url', 'max:2000'],
            'state' => ['required', 'string', 'min:16', 'max:256'],
        ];
    }

    /**
     * The operation the reauthentication is for.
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
    public function redirectUri(): string
    {
        return (string) $this->validated('redirectUri');
    }

    /**
     * The client's value.
     */
    public function state(): string
    {
        return (string) $this->validated('state');
    }
}
