<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether a refund order may name nobody as its orderer yet (docs/design.md PAY-10,
 * EVT-8), and keeps the answer once it is yes: a migration is never taken back, so the column stays
 * nullable. Until the migration that lets it be null has run, a refund that no person stands behind is
 * ordered and confirmed in the name of the person it is for, as before, so a server whose code is newer
 * than its database keeps giving back the registrations of a canceled event.
 */
final class RefundOrderedByColumn
{
    /** Whether the column was found to take null. */
    private bool $nullable = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether `refund_orders.ordered_by_person_id` takes null, asked until it does.
     */
    public function allowsNull(): bool
    {
        if (! $this->nullable) {
            $this->nullable = $this->database->selectOne(
                "SELECT 1 AS found FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'refund_orders' AND column_name = 'ordered_by_person_id' AND is_nullable = 'YES'",
            ) !== null;
        }

        return $this->nullable;
    }
}
