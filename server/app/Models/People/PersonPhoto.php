<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\PersonPhotos;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's photo (docs/design.md MEM-13): the record the picture belongs to, kept through the stored
 * files under the purpose {@see PersonPhotos::PURPOSE}. A person has at most one. The picture itself is
 * reached only through this record, and the record is removed only after its file
 * ({@see PersonPhotos::remove()}). It is part of its person's profile (MEM-13), so it says whose it is,
 * and its file is given to a caller who sees that class of the person; it shows in the website directory only
 * where its person chose so (DIR-1).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose photo it is.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('person_photos')]
#[Fillable(['person_id'])]
final class PersonPhoto extends Model implements AuditedRecord, RecordOfPerson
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
            'person_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * The person whose photo it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names a photo through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
