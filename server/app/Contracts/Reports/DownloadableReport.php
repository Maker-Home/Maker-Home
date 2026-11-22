<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

/**
 * A report whose done run is given as a file, because the file is read into another system
 * (docs/design.md REP-3, REP-7): the voting roll, which the vote's outside tool reads (MEM-17), and the
 * accounting file, which the accounting package reads (PAY-15). No other report is given as a file.
 */
interface DownloadableReport extends ReportDefinition {}
