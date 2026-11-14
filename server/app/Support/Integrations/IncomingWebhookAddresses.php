<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * The address a plugin's outside system calls (docs/design.md INT-9): the server's own address, then
 * the operation's path for that plugin. A plugin that has no address now has none here.
 */
final readonly class IncomingWebhookAddresses
{
    /**
     * @param  string  $serverAddress  The server's own address, as the environment gives it.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The plugin's address, or null when it has none.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function of(InstalledPlugin $plugin): ?string
    {
        return $plugin->hasAddress()
            ? rtrim($this->serverAddress, '/').'/api/v1/plugins/'.$plugin->id->value.'/incomingWebhooks'
            : null;
    }
}
