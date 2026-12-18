<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\People\SuspensionService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A suspension of a person (docs/design.md MEM-10): who, why, from when, until when and by whom. It
 * holds from `starts_at` until `ends_at`, or until it is lifted, which sets `ends_at` to that moment and
 * names who lifted it. Whether a person is suspended is derived from these rows at the moment asked,
 * and the row stays as history. It is separate from payment. Made and lifted only through
 * {@see SuspensionService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person suspended.
 * @property string $reason Why, as the admin wrote it.
 * @property CarbonImmutable $starts_at
 * @property ?CarbonImmutable $ends_at When it ends or ended; null while it holds until lifted.
 * @property ?int $suspended_by_person_id The person who suspended them; null where an integration key did.
 * @property ?int $suspended_by_integration_key_id The integration key that suspended them, where a key called alone; null where a person did.
 * @property ?int $lifted_by_person_id Who lifted it; null unless it was lifted.
 * @property ?int $lifted_by_integration_key_id The integration key that lifted it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('suspensions')]
#[Fillable(['person_id', 'reason', 'starts_at', 'ends_at', 'suspended_by_person_id', 'suspended_by_integration_key_id', 'lifted_by_person_id', 'lifted_by_integration_key_id'])]
final class Suspension extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Why a person was suspended may say something personal, so it is
     * sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Sensitive,
            'starts_at' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
            'suspended_by_person_id' => AuditClass::Ordinary,
            'suspended_by_integration_key_id' => AuditClass::Ordinary,
            'lifted_by_person_id' => AuditClass::Ordinary,
            'lifted_by_integration_key_id' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'suspended_by_person_id' => AuditReference::toRecord(Person::class),
            'suspended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'lifted_by_person_id' => AuditReference::toRecord(Person::class),
            'lifted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a suspension through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * Why a person was suspended is a field of that person, read in the trail by whoever may see their
     * suspension today: the admin class (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'reason' => [new PersonField(PersonResource::class, 'suspension')],
            ],
            'person_id',
        );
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
            'person_id' => 'integer',
            'suspended_by_person_id' => 'integer',
            'suspended_by_integration_key_id' => 'integer',
            'lifted_by_person_id' => 'integer',
            'lifted_by_integration_key_id' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
