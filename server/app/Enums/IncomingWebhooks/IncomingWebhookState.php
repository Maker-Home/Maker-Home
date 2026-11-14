<?php

declare(strict_types=1);

namespace App\Enums\IncomingWebhooks;

/**
 * Where a stored incoming call stands (docs/design.md OPS-13, D164).
 *
 * A waiting call waits for its record's job. A failed one holds every later call about its record until
 * it is replayed. A refused one was not proven: it is kept for the log, with why in its last error, and
 * holds nothing, since a call nobody proved must not be able to stop a record's calls. The API gives each
 * state by its own value.
 */
enum IncomingWebhookState: string
{
    /** Stored, and waiting for its record's job. */
    case Waiting = 'waiting';

    /** Processed; processing it again has no further effect. */
    case Processed = 'processed';

    /** Its processing failed; it holds every later call about its record until it is replayed. */
    case Failed = 'failed';

    /** Not proven; kept for the log, with why in its last error, and holding nothing. */
    case Refused = 'refused';

}
