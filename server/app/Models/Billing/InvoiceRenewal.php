<?php

declare(strict_types=1);

namespace App\Models\Billing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Memberships\Membership;
use App\Models\People\WritesMoments;
use App\Services\Billing\RenewalsByInvoice;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A change of how a membership renews (docs/design.md MIG-27, PAY-13): from then on it renews by invoice,
 * raised on its billing day and told to its payer, and never charged to a saved method; or it no longer
 * does. Rows are only added, and the newest row of a membership says how it renews: one with no row is
 * charged. Who made the change is in its audit entry. Written and read only through
 * {@see RenewalsByInvoice}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id The membership.
 * @property bool $renews_by_invoice Whether it renews by invoice from this change on.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('invoice_renewals')]
#[Fillable(['membership_id', 'renews_by_invoice'])]
final class InvoiceRenewal extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. How a membership renews is no secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'renews_by_invoice' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'membership_id' => AuditReference::toRecord(Membership::class),
        ];
    }

    /**
     * The trail names an invoice renewal through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
    }

    /**
     * It names no person, so a merge moves nothing of it.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'membership_id' => 'integer',
            'renews_by_invoice' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
