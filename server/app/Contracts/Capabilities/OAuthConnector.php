<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginOwnAbility;
use App\Support\Refusal;

/**
 * The calls of {@see PluginOwnAbility::ConnectsWithOAuth} (docs/design.md INT-17): a plugin connected to its
 * outside system by OAuth's authorization code grant implements this beside its capability's contract.
 *
 * The core makes the state, keeps it for one use, tied to the plugin and the admin, and checks it before
 * the plugin is handed what came back. The plugin keeps its tokens as secrets of its own store (SEC-4).
 * The core holds the plugin's connection lock around every call of this contract and around every other
 * call that may renew its tokens, so two renewals never race: a renewal replaces the refresh token.
 */
interface OAuthConnector
{
    /**
     * The address at the outside system where the admin grants access.
     *
     * @param  string  $state  The state of one use, to send and have sent back.
     * @param  string  $returnAddress  Where the outside system sends the admin back.
     * @return string|Refusal A refusal with code `settingsNeeded` while the settings it needs to ask are unset.
     */
    public function authorizationAddress(string $state, string $returnAddress): string|Refusal;

    /**
     * Exchange what came back for tokens, and keep them.
     *
     * @param  OAuthReturn  $returned  What came back.
     * @return true|Refusal A refusal with code `unavailable` when the outside system refused the code or
     *                      cannot be asked now, in its own words.
     */
    public function finishConnection(OAuthReturn $returned): true|Refusal;

    /**
     * Renew the tokens now, so a renewal value that ends when unused is used. Nothing is asked when it
     * is not connected.
     *
     * @return true|Refusal A refusal with code `unavailable` when the outside system refused it: it must
     *                      then be connected again.
     */
    public function renewConnection(): true|Refusal;

    /**
     * Revoke the tokens at the outside system, and forget them.
     *
     * @return true|Refusal A refusal with code `unavailable` when the outside system cannot be asked now;
     *                      the tokens are forgotten all the same.
     */
    public function disconnect(): true|Refusal;

    /**
     * Whether it holds tokens, from its own store alone, with no call out.
     */
    public function connected(): bool;
}
