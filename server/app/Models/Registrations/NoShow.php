<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Registrations\CheckIns;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A registration marked a no-show at its session by whoever takes its attendance (docs/design.md EVT-9):
 * one for a registration, and never beside a check-in, which clears it. The mark changes nothing of whether the person attended. Written only through
 * {@see CheckIns}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id
 * @property CarbonImmutable $created_at When it was marked.
 * @property CarbonImmutable $updated_at
 */
#[Table('no_shows')]
#[Fillable(['registration_id'])]
final class NoShow extends Model implements AuditedRecord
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
        $classes = [];
        foreach (['public_id', 'registration_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: the registration.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'registration_id' => AuditReference::toRecord(Registration::class),
        ];
    }

    /**
     * The trail names a no-show through its registration (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'registration_id';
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
            'registration_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
