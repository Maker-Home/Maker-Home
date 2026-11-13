<?php

declare(strict_types=1);

namespace App\Enums\IncomingWebhooks;

/**
 * Where a stored incoming call stands, as the API gives it (docs/design.md OPS-13).
 */
enum IncomingWebhookListedState: string
{
    case Waiting = 'waiting';
    case Processed = 'processed';
    case Failed = 'failed';

    /**
     * The stored states it stands for.
     *
     * @return list<IncomingWebhookState>
     */
    public function states(): array
    {
        return match ($this) {
            self::Waiting => [IncomingWebhookState::Waiting],
            self::Processed => [IncomingWebhookState::Processed],
            self::Failed => [IncomingWebhookState::Failed, IncomingWebhookState::Refused],
        };
    }
}
