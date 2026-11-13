<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Capabilities\MessageTransport;
use App\Support\Integrations\InstalledProvider;

/**
 * A message transport as the registry handed it, guarded, with the provider it is (docs/design.md
 * INT-11, MSG-1).
 */
final readonly class HandedTransport
{
    /**
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  MessageTransport  $transport  The transport, inside its guard.
     */
    public function __construct(
        public InstalledProvider $provider,
        public MessageTransport $transport,
    ) {}
}
