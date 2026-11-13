<?php

declare(strict_types=1);

namespace App\Enums\IncomingWebhooks;

/**
 * Where a stored incoming call stands (docs/design.md OPS-13, D164).
 *
 * A waiting call waits for its record's job. A failed one holds every later call about its record until
 * it is replayed. A refused one was not proven: it is kept for the log and holds nothing, since a call
 * nobody proved must not be able to stop a record's calls.
 */
enum IncomingWebhookState: string
{
    case Waiting = 'waiting';
    case Processed = 'processed';
    case Failed = 'failed';
    case Refused = 'refused';

    /**
     * How the API gives it: the designed contract has no word for a refused call, so it is a failed one
     * whose last error says it was not proven.
     */
    public function listed(): IncomingWebhookListedState
    {
        return match ($this) {
            self::Waiting => IncomingWebhookListedState::Waiting,
            self::Processed => IncomingWebhookListedState::Processed,
            self::Failed, self::Refused => IncomingWebhookListedState::Failed,
        };
    }
}
