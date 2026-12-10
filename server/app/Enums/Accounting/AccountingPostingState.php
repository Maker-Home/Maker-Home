<?php

declare(strict_types=1);

namespace App\Enums\Accounting;

/**
 * Where a record's posting to the books stands (docs/design.md PAY-15, QBO-5).
 */
enum AccountingPostingState: string
{
    /** Tried or not yet, and to be tried again by the job. */
    case Waiting = 'waiting';

    /** In the books, under the plugin's reference. */
    case Posted = 'posted';

    /** Refused for something that may pass later; the job tries again at its next time. */
    case Failed = 'failed';

    /** Refused for something a person must mend: a mapping, a vendor to pick, a connection; it waits for Retry. */
    case NeedsPerson = 'needsPerson';

    /** Its object was deleted in the books; it is made again only by Post again. */
    case DeletedThere = 'deletedThere';

    /**
     * A payment company's sale, refund or payout queued while the plugin posted that company's sales, whose switch
     * is now off: it is not posted, and waits until the switch is on again (QBO-8).
     */
    case SwitchOff = 'switchOff';
}
