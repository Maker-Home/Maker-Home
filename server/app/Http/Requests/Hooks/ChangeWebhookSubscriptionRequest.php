<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\Catalogue\HookName;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Hooks\HookNames;
use Illuminate\Validation\Rule;

/**
 * The input of changing an outgoing webhook subscription (docs/design.md INT-8): only the fields sent
 * are changed, and at least one is sent.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
final class ChangeWebhookSubscriptionRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'address' => ['sometimes', 'string', 'url', 'max:2000'],
            'hooks' => ['sometimes', 'list', 'min:1', 'max:200'],
            'hooks.*' => [Rule::enum(HookName::class)],
            'carriesPersonalData' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The new address; null when not sent.
     */
    public function address(): ?string
    {
        $address = $this->validated('address');

        return is_string($address) ? $address : null;
    }

    /**
     * The new hooks, each once, in the order sent; null when not sent.
     *
     * @return ?list<HookName>
     */
    public function hooks(): ?array
    {
        $hooks = $this->validated('hooks');

        return is_array($hooks) ? HookNames::of($hooks) : null;
    }

    /**
     * Whether it carries personal data from now; null when not sent.
     */
    public function carriesPersonalData(): ?bool
    {
        $carries = $this->validated('carriesPersonalData');

        return is_bool($carries) ? $carries : null;
    }
}
