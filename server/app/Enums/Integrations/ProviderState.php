<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * How far a provider is in use (docs/design.md INT-15). A provider whose folder is in place and that no
 * admin has enabled is off.
 */
enum ProviderState: string
{
    /** In use. */
    case InUse = 'inUse';

    /** It takes on nothing new and goes on serving what it already has. */
    case Closing = 'closing';

    /** It does nothing new and can still be asked about the past: a refund, a dispute, a delivery record. */
    case HistoryOnly = 'historyOnly';

    /** Off: the core is never handed it, and it has no address for incoming calls. */
    case Off = 'off';

    /**
     * Whether the core may give it something new to do.
     */
    public function takesOnNew(): bool
    {
        return $this === self::InUse;
    }

    /**
     * Whether the core is handed it at all.
     */
    public function isHanded(): bool
    {
        return $this !== self::Off;
    }
}
