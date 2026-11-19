<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record that is written by whoever manages agreements while it must be signed (docs/design.md CNT-7, AGR-1,
 * PRM-15): a document. Whether it must be signed is the record's to say, read each time it is asked, so a
 * document whose signing is turned on is written by the admins who manage agreements, and by nobody else, at
 * once. The permission function answers the relationship `agreementManager` for it.
 */
interface AgreementManagedRecord
{
    /**
     * Whether the record must be signed now.
     */
    public function mustBeSigned(): bool;
}
