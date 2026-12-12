<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\OAuthCallback;
use App\Contracts\Capabilities\OAuthConnector;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A plugin's OAuth connection as the core is handed it (docs/design.md INT-11, INT-17): every call goes
 * through the guard. The lock that keeps two renewals apart is the caller's ({@see PluginConnections}).
 */
final readonly class GuardedOAuthConnector implements OAuthConnector
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  OAuthConnector  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private OAuthConnector $inner,
    ) {}

    /**
     * The address where the admin grants access, guarded: an https address.
     *
     * @param  string  $state  The state.
     * @param  string  $redirectUrl  Where the admin is sent back.
     */
    #[\Override]
    public function authorizationUrl(string $state, string $redirectUrl): string|Refusal
    {
        return $this->guard->call($this->plugin, $this->action('authorizationUrl'), fn (): string|Refusal => $this->inner->authorizationUrl($state, $redirectUrl), static fn (mixed $answer): bool => is_string($answer) && str_starts_with($answer, 'https://'));
    }

    /**
     * Exchange what came back, guarded.
     *
     * @param  OAuthCallback  $callback  What came back.
     */
    #[\Override]
    public function handleCallback(OAuthCallback $callback): true|Refusal
    {
        return $this->guard->call($this->plugin, $this->action('handleCallback'), fn (): true|Refusal => $this->inner->handleCallback($callback), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Renew the tokens, guarded.
     */
    #[\Override]
    public function refreshToken(): true|Refusal
    {
        return $this->guard->call($this->plugin, $this->action('refreshToken'), fn (): true|Refusal => $this->inner->refreshToken(), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Revoke and forget the tokens, guarded.
     */
    #[\Override]
    public function disconnect(): true|Refusal
    {
        return $this->guard->call($this->plugin, $this->action('disconnect'), fn (): true|Refusal => $this->inner->disconnect(), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Whether it holds tokens; false where the plugin faults.
     */
    #[\Override]
    public function isConnected(): bool
    {
        return $this->guard->call($this->plugin, $this->action('isConnected'), fn (): bool => $this->inner->isConnected(), static fn (mixed $answer): bool => is_bool($answer)) === true;
    }

    /**
     * The action a fault keeps for one call.
     *
     * @param  string  $method  The method.
     */
    private function action(string $method): string
    {
        return $this->plugin->manifest->actionPrefix().'.oauth.'.$method;
    }
}
