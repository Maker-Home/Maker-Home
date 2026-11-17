<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record of one person that another person may be billed for (docs/design.md PRM-15, SVC-8): a
 * recurring item taken for a member of a household is charged to whoever paid for them when it was
 * taken. The permission function gives that payer the relationship `payer` to the record itself, whether
 * or not they are related to its person now, so nobody is charged for what they cannot see and stop. It
 * gives them nothing of the person the record belongs to.
 */
interface RecordPaidByPerson extends RecordOfPerson
{
    /**
     * The row key of the person the record is billed to: a key the server keeps, never one that leaves it.
     */
    public function payerKey(): int;
}
