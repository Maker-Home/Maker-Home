<?php

declare(strict_types=1);

namespace App\Support\Broadcasts;

use App\Services\MailingLists\SubscriptionLinks;

/**
 * The one-click unsubscribe address an email of a broadcast names (docs/design.md MSG-5, SEC-32): the API's own
 * one-click operation at the server's own address, with the secret of the link to manage subscriptions the
 * email carries in its query, and never in its path.
 */
final readonly class OneClickAddresses
{
    /**
     * @param  string  $serverAddress  The server's own address, with its scheme, as the environment gives it.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The address for one link's secret.
     *
     * @param  string  $secret  The link's secret.
     */
    public function for(#[\SensitiveParameter] string $secret): string
    {
        return rtrim($this->serverAddress, '/').SubscriptionLinks::ONE_CLICK_PATH.'?secret='.rawurlencode($secret);
    }
}
