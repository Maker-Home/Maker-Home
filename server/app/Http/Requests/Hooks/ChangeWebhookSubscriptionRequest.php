<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\Catalogue\HookName;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Hooks\HookNames;
use Illuminate\Validation\Rule;

/**
 * The input of changing an outgoing webhook subscription (INT-8): only the fields sent are changed, and
 * at least one is sent.
 */
#[Example(['url' => 'https://hooks.example.org/makerhome', 'hooks' => ['person.created']])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('The outside https URL every delivery is sent to from now; a new address gives a new signing secret.', field: 'url')]
#[Describes('The hooks it chooses, each once, sent whole.', field: 'hooks')]
final class ChangeWebhookSubscriptionRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    #[\Override]
    public function rules(): array
    {
        return [
            'url' => ['sometimes', 'string', 'url', 'max:2000'],
            'hooks' => ['sometimes', 'list', 'min:1', 'max:200'],
            'hooks.*' => [Rule::enum(HookName::class)],
        ];
    }

    /** The new URL; null when not sent. */
    public function webhookUrl(): ?string
    {
        $url = $this->validated('url');

        return is_string($url) ? $url : null;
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
}
