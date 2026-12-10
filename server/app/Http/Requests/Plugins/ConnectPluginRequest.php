<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of connecting a plugin by OAuth (docs/design.md INT-17): the address the company sends the
 * admin back to, which the plugin's app at the company must list.
 */
#[Describes('The https address the company sends the admin back to, with the code and the state, once access is granted. The plugin\'s app at the company must list it exactly. The frontend that sent it passes what comes back to finishPluginConnection.', field: 'returnAddress')]
final class ConnectPluginRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'returnAddress' => ['required', 'string', 'url:https', 'max:2000'],
        ];
    }

    /**
     * The address.
     */
    public function returnAddress(): string
    {
        return (string) $this->validated('returnAddress');
    }
}
