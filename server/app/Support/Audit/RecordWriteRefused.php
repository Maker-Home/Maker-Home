<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * A statement would have written a record table around the audit path, or written a working or audit
 * table by a way that is not its own, and the write guard stopped it before it reached the database.
 *
 * Thrown, not returned: no caller expects it, and the code that sent the statement is the bug. The
 * message names the table and what to use instead, and never the statement's values.
 */
final class RecordWriteRefused extends \LogicException {}
