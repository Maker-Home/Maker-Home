<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Where a command was run from, as the audit trail records a write from the command line: the host and
 * the operating-system account of the person at the terminal (docs/design.md OPS-31, AUD-1).
 */
interface OperatorDetails
{
    /**
     * The host the command was run on: the server's own name, never a container's.
     */
    public function host(): string;

    /**
     * The operating-system account that ran it: its login name, or its numeric id when it has none.
     */
    public function account(): string;
}
