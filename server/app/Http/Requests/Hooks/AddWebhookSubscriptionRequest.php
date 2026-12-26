<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\Catalogue\HookName;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hooks\HookNames;
use Illuminate\Validation\Rule;

/**
 * The input of subscribing an outside URL (INT-8): the URL and the hooks it chooses. Whether the URL may
 * be called is the operation's to answer.
 */
#[Example(['url' => 'https://listener.example.org/hooks', 'hooks' => ['person.created', 'membership.lapsed']])]
#[Describes('The outside https URL every delivery is sent to.', field: 'url')]
#[Describes('The hooks it chooses, each once.', field: 'hooks')]
final class AddWebhookSubscriptionRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    #[\Override]
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'url', 'max:2000'],
            'hooks' => ['required', 'list', 'min:1', 'max:200'],
            'hooks.*' => [Rule::enum(HookName::class)],
        ];
    }

    /** The URL, as sent. */
    public function webhookUrl(): string
    {
        return (string) $this->validated('url');
    }

    /**
     * The hooks it chooses, each once, in the order sent.
     *
     * @return list<HookName>
     */
    public function hooks(): array
    {
        $hooks = $this->validated('hooks');

        return is_array($hooks) ? HookNames::of($hooks) : [];
    }
}
