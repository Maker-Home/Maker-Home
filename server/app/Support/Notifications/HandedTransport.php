<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Support\Integrations\InstalledPlugin;

/**
 * A message transport as the registry handed it, guarded, with the plugin it is (docs/design.md
 * INT-11, MSG-1).
 */
final readonly class HandedTransport
{
    /**
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  MessageTransportInterface  $transport  The transport, inside its guard.
     */
    public function __construct(
        public InstalledPlugin $plugin,
        public MessageTransportInterface $transport,
    ) {}
}
