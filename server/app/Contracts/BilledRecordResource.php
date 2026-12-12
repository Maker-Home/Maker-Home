<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\PublicId;

/**
 * A person's record that is billed to a person of its own ({@see Permissions\RecordPaidByPerson}), as the
 * API gives it (docs/design.md SVC-8, SEC-10): a recurring item taken for a member of a household is
 * charged to whoever paid for them when it was taken. Where the caller is that payer, the answer writer
 * gives this record, and the records it holds of its own person, as it gives the caller their own, whether
 * or not the caller is related to that person now. Nothing else of that person is given by it.
 */
interface BilledRecordResource extends PersonRecordResource
{
    /**
     * The person the record is billed to; null where no field names one.
     */
    public function payerId(): ?PublicId;
}
