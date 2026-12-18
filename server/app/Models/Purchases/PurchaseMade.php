<?php

declare(strict_types=1);

namespace App\Models\Purchases;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Purchases\PurchaseMadeType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing completing a purchase made (docs/design.md PAY-2): its type and its public id, written once.
 *
 * @property int $id
 * @property string $public_id
 * @property int $purchase_id
 * @property int $position From 0, in the order it was made.
 * @property PurchaseMadeType $type
 * @property string $made_reference The public id of what was made.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('purchase_made')]
#[Fillable(['purchase_id', 'position', 'type', 'made_reference'])]
final class PurchaseMade extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'purchase_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'made_reference' => AuditClass::Ordinary,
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
            'purchase_id' => AuditReference::toRecord(Purchase::class),
        ];
    }

    /**
     * The trail names what a purchase made through its purchase (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'purchase_id';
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
            'purchase_id' => 'integer',
            'position' => 'integer',
            'type' => PurchaseMadeType::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
