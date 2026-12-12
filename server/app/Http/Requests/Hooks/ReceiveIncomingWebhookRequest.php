<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\OpaqueBodyRequest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * The input of a call from a plugin's outside system (docs/design.md INT-9): a body whose shape belongs
 * to the plugin, taken as it arrived, with its type and its headers. It declares no field: the body is
 * not read as fields at all, and any query field is refused.
 */
final class ReceiveIncomingWebhookRequest extends ApiRequest implements OpaqueBodyRequest
{
    /**
     * No fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [];
    }

    /**
     * The call, as it arrived now.
     *
     * @param  ClockInterface  $clock  The time now.
     */
    public function call(ClockInterface $clock): IncomingWebhook
    {
        $headers = [];
        foreach ($this->headers->all() as $name => $values) {
            $first = $values[0] ?? null;
            if (is_string($first)) {
                $headers[strtolower((string) $name)] = $first;
            }
        }

        return new IncomingWebhook($this->getContent(), $this->headers->get('Content-Type'), $headers, CarbonImmutable::instance($clock->now())->utc()->toDateTimeImmutable());
    }

    /**
     * Refuse any query field. The body is the plugin's, so none of it is a field.
     *
     * @param  Validator  $validator  The validation, which gains an error for each query field.
     */
    #[\Override]
    protected function validateNoUnknownFields(Validator $validator): void
    {
        foreach (array_keys($this->query->all()) as $field) {
            $validator->errors()->add((string) $field, 'The operation takes no such field.');
        }
    }
}
