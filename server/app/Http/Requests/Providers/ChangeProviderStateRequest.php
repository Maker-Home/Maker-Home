<?php

declare(strict_types=1);

namespace App\Http\Requests\Providers;

use App\Enums\Integrations\ProviderState;
use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Rule;

/**
 * The input of changing a provider's state (docs/design.md INT-15): the state.
 */
final class ChangeProviderStateRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['state' => ['required', Rule::enum(ProviderState::class)]];
    }

    /**
     * The state asked for.
     */
    public function state(): ProviderState
    {
        return ProviderState::from((string) $this->validated('state'));
    }
}
