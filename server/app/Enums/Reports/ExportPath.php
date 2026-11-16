<?php

declare(strict_types=1);

namespace App\Enums\Reports;

/**
 * The way a report's rows left the system, as an export records it (docs/design.md REP-7).
 */
enum ExportPath: string
{
    /** A run's rows downloaded as a file, of a report that holds no personal data. */
    case Download = 'download';

    /** A run's rows downloaded as a file with the permission to export personal data and a reauthentication. */
    case PersonalDownload = 'personalDownload';

    /** A run's result shown to the person who ran it, the reading of a report that holds personal data (AUD-2). */
    case Shown = 'shown';

    /** A run's result answered to an integration key (REP-6). */
    case KeyPull = 'keyPull';

    /** A run made for each holder of a role by a schedule (REP-5). */
    case Schedule = 'schedule';
}
