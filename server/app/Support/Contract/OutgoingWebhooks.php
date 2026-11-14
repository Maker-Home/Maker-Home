<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * The calls the server makes to outside addresses, as each sending part declares them in its
 * service provider's `boot()` (docs/design.md API-1): the generator writes the contract's `webhooks` block from
 * them. One per process, bound as a singleton.
 */
final class OutgoingWebhooks
{
    /** @var array<string, OutgoingWebhook> By name. */
    private array $declared = [];

    /**
     * Declare one.
     *
     * @param  OutgoingWebhook  $webhook  The call.
     *
     * @throws \LogicException When its name is declared already.
     */
    public function declare(OutgoingWebhook $webhook): void
    {
        if (isset($this->declared[$webhook->name])) {
            throw new \LogicException("The outgoing webhook {$webhook->name} is declared twice.");
        }
        $this->declared[$webhook->name] = $webhook;
    }

    /**
     * Every one declared, by name in name order.
     *
     * @return array<string, OutgoingWebhook>
     */
    public function all(): array
    {
        $declared = $this->declared;
        ksort($declared, SORT_STRING);

        return $declared;
    }
}
