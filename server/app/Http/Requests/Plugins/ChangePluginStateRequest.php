<?php

declare(strict_types=1);

namespace App\Http\Requests\Plugins;

use App\Enums\Integrations\PluginState;
use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Rule;

/**
 * The input of changing a plugin's state (docs/design.md INT-15): on or off.
 */
final class ChangePluginStateRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['state' => ['required', Rule::enum(PluginState::class)]];
    }

    /**
     * The state asked for.
     */
    public function state(): PluginState
    {
        return PluginState::from((string) $this->validated('state'));
    }
}
