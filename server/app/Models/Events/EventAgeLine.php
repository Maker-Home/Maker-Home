<?php

declare(strict_types=1);

namespace App\Models\Events;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Events\AgeLine;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Events\EventRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An event's line for one age band (docs/design.md AGE-4), named by the age the band starts at. A band with
 * no line comes alone. Written only through {@see EventRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property int $from_age The age the band starts at, in whole years.
 * @property AgeLine $line
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_age_lines')]
#[Fillable(['event_id', 'from_age', 'line'])]
final class EventAgeLine extends Model implements AuditedRecord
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
            'event_id' => AuditClass::Ordinary,
            'from_age' => AuditClass::Ordinary,
            'line' => AuditClass::Ordinary,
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
        return ['event_id' => AuditReference::toRecord(Event::class)];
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
            'event_id' => 'integer',
            'from_age' => 'integer',
            'line' => AgeLine::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
