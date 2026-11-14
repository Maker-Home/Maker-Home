<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\Catalogue\HookName;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Hooks\HookNames;
use Illuminate\Validation\Rule;

/**
 * The input of subscribing an outside address (docs/design.md INT-8): the address, the hooks it chooses,
 * and whether its deliveries carry personal data. Whether the address may be called, and whether the
 * caller may mark it as carrying personal data, are the operation's to answer.
 */
#[InputDefault('carriesPersonalData', false)]
#[Example(['address' => 'https://listener.example.org/hooks', 'hooks' => ['person.created', 'membership.lapsed']])]
final class AddWebhookSubscriptionRequest extends ApiRequest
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
            'address' => ['required', 'string', 'url', 'max:2000'],
            'hooks' => ['required', 'list', 'min:1', 'max:200'],
            'hooks.*' => [Rule::enum(HookName::class)],
            'carriesPersonalData' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The address, as sent.
     */
    public function address(): string
    {
        return (string) $this->validated('address');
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

    /**
     * Whether its deliveries carry personal data; no when not sent.
     */
    public function carriesPersonalData(): bool
    {
        return $this->validated('carriesPersonalData', InputDefault::of(self::class, 'carriesPersonalData')) === true;
    }
}
