<?php

declare(strict_types=1);

namespace App\Models\Pricing;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Pricing\TaxTable;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One rate of one tax of a tax class (docs/design.md PAY-66): the tax's name, its rate as a whole count of
 * millionths (7.5% is 75000), and the day it starts. A rate is never edited: a new rate of the same name
 * takes over from its own day, a newer rate of the same name for the same day corrects it, and a rate of
 * nothing ends the tax. Two names on one class are two taxes
 * on one line, the state's and the county's. Only ever added, through {@see TaxTable}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tax_class_id
 * @property string $name
 * @property int $rate_millionths
 * @property string $starts_on The first day it is in force, `Y-m-d`, in the organization's time zone.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('taxes')]
#[Fillable(['tax_class_id', 'name', 'rate_millionths', 'starts_on'])]
final class Tax extends Model implements AuditedRecord, Referable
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
            'tax_class_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'rate_millionths' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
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
        return ['tax_class_id' => AuditReference::toRecord(TaxClass::class)];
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
            'tax_class_id' => 'integer',
            'rate_millionths' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
