<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of connecting a plugin by OAuth (INT-17): the address the company sends the
 * admin back to, which the plugin's app at the company must list.
 */
#[Example(['returnUrl' => 'https://frontend.example.org/admin/plugins/Pm3xR7cV/connected'])]
#[Describes('The https address the company sends the admin back to, with the code and the state, once access is granted. The plugin\'s app at the company must list it exactly. The frontend that sent it passes what comes back to finishPluginConnection.', field: 'returnUrl')]
final class ConnectPluginRequest extends ApiRequest
{
    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'returnUrl' => ['required', 'string', 'url:https', 'max:2000'],
        ];
    }

    /** The address. */
    public function returnUrl(): string
    {
        return (string) $this->validated('returnUrl');
    }
}
