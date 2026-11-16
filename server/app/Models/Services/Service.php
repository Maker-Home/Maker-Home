<?php

declare(strict_types=1);

namespace App\Models\Services;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Services\ServiceTakenBy;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Pricing\TaxTable;
use App\Services\Services\Services;
use App\Support\Memberships\GracePeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An extra service a member pays for (docs/design.md SVC-1, SVC-3, PAY-67): its name, who may take it,
 * its grace past a paid term, the tax class its lines are set apart in where it differs from the class of
 * its type of line, whether it is offered, and whether it hands out numbered units, which is fixed when it
 * is made. Each term it is offered on is a {@see ServiceTerm}, with the term's price; each unit is a
 * {@see ServiceUnit}. A service's name is data, never code. Made and changed only through {@see Services}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property bool $numbered Whether it hands out numbered units, so that it is limited to them.
 * @property ServiceTakenBy $taken_by
 * @property int $grace_period_seconds How long past the last paid day a holding of it is in grace.
 * @property ?string $tax_class_key The key of the tax class its lines are set apart in; null for the class
 *                                  of its type of line. Set only by the tax table ({@see TaxTable::setApart()}).
 * @property ?string $tax_class_advised_by On whose advice its lines were set apart in their class, which a
 *                                         taxed class requires (PAY-72); null where nobody's was given.
 * @property bool $offered Whether it may be taken now.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('services')]
#[Fillable(['name', 'numbered', 'taken_by', 'grace_period_seconds', 'offered'])]
final class Service extends Model implements AuditedRecord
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
            'name' => AuditClass::Ordinary,
            'numbered' => AuditClass::Ordinary,
            'taken_by' => AuditClass::Ordinary,
            'grace_period_seconds' => AuditClass::Ordinary,
            'tax_class_key' => AuditClass::Ordinary,
            'tax_class_advised_by' => AuditClass::Ordinary,
            'offered' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The name names the service in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['name'];
    }

    /**
     * The grace in whole days, a part of a day counting as a day, as a plan's is counted.
     */
    public function graceDays(): int
    {
        return GracePeriods::daysOf($this->grace_period_seconds);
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
            'numbered' => 'boolean',
            'taken_by' => ServiceTakenBy::class,
            'grace_period_seconds' => 'integer',
            'offered' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
