<?php

declare(strict_types=1);

namespace App\Models\Services;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Memberships\PlanTerm;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Services\Services;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One term an extra service is offered on (docs/design.md SVC-1, SVC-3): its length, monthly or yearly,
 * and the price of one term of that length, in minor units of the organization's currency and never below
 * nothing. A service has at most one for each length. A term taken off is kept, as not offered, since a
 * holding may name it, and is offered again by being set once more. Written only through {@see Services}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_id
 * @property PlanTerm $term
 * @property int $price_amount The price of one term, in minor units.
 * @property string $price_currency The ISO 4217 code.
 * @property bool $offered Whether the service may be taken on it now.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('service_terms')]
#[Fillable(['service_id', 'term', 'price_amount', 'price_currency', 'offered'])]
final class ServiceTerm extends Model implements AuditedRecord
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
            'service_id' => AuditClass::Ordinary,
            'term' => AuditClass::Ordinary,
            'price_amount' => AuditClass::Ordinary,
            'price_currency' => AuditClass::Ordinary,
            'offered' => AuditClass::Ordinary,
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
        return ['service_id' => AuditReference::toRecord(Service::class)];
    }

    /**
     * The price of one term.
     */
    public function price(): Money
    {
        return new Money($this->price_amount, $this->price_currency);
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
            'service_id' => 'integer',
            'term' => PlanTerm::class,
            'price_amount' => 'integer',
            'offered' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
