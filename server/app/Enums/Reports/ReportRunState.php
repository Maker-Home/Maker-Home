<?php

declare(strict_types=1);

namespace App\Enums\Reports;

/**
 * How far a run of a report has come (docs/design.md REP-8).
 */
enum ReportRunState: string
{
    /** A heavy report, waiting for the worker or being worked. */
    case Waiting = 'waiting';

    /** Its result is kept and can be read. */
    case Done = 'done';

    /** It could not be worked; nothing is kept. */
    case Failed = 'failed';
}
