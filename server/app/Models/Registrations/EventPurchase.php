<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\Event;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Services\Registrations\EventPurchases;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The event a purchase of seats is for (docs/design.md EVT-4, EVT-6): one row for each such purchase,
 * written once when it is opened, so the seats its open purchases hold are counted with the event's own.
 * It names no person. Written only through {@see EventPurchases}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $purchase_id
 * @property int $event_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_purchases')]
#[Fillable(['purchase_id', 'event_id'])]
final class EventPurchase extends Model implements AuditedRecord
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
            'event_id' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
            'event_id' => AuditReference::toRecord(Event::class),
        ];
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
            'event_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
