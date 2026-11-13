<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * The address a provider's outside system calls (docs/design.md INT-9): the server's own address, then
 * the operation's path for that provider. A provider that has no address now has none here.
 */
final readonly class IncomingWebhookAddresses
{
    /**
     * @param  string  $serverAddress  The server's own address, as the environment gives it.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The provider's address, or null when it has none.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public function of(InstalledProvider $provider): ?string
    {
        return $provider->hasAddress()
            ? rtrim($this->serverAddress, '/').'/api/v1/providers/'.$provider->id->value.'/incomingWebhooks'
            : null;
    }
}
