<?php

declare(strict_types=1);

namespace App\Models\Certifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Certifications\GrantMethod;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One grant under a holding of a certification (docs/design.md CERT-3, CERT-4, CERT-7, CERT-13, CERT-15):
 * how it was made, who granted it, the class it came from, its note, when it was made, the first day of the
 * period it gives, and the requirements a grant by hand was made past. A renewal's period starts the day
 * after the period before it ends, early or late; a first grant's, and one after a lapse, the day it is
 * made. Grants are only ever added to: nothing changes one but a merge, which moves whom it names. Written
 * only through {@see CertificationHoldings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $certification_holding_id The holding it is under.
 * @property GrantMethod $method How it was made.
 * @property ?int $granted_by_person_id Who granted it; null where nobody on record did, as for an import.
 * @property ?int $granted_by_integration_key_id The integration key that granted it, where a key called alone; null otherwise.
 * @property ?int $session_id The class it came from; null for one not granted by a class.
 * @property ?string $note What whoever granted it wrote, 1 to 500 characters; null for none.
 * @property CarbonImmutable $granted_at When it was made.
 * @property string $period_starts_on The first day of the period it gives, `Y-m-d`.
 * @property ?list<array{type: string, document: ?array{id: string, title: string}, accepts: ?string}> $unmet_requirements The requirements of the joined list the person did not meet when it was granted by hand past them, in its order, each by its type, the agreement's public id and its title at that moment, and the credential that meets it; null for a grant made with every one met.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('certification_grants')]
#[Fillable(['certification_holding_id', 'method', 'granted_by_person_id', 'granted_by_integration_key_id', 'session_id', 'note', 'granted_at', 'period_starts_on', 'unmet_requirements'])]
final class CertificationGrant extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a grant is secret, and its note is the words of whoever granted it, which the holder reads too.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'certification_holding_id' => AuditClass::Ordinary,
            'method' => AuditClass::Ordinary,
            'granted_by_person_id' => AuditClass::Ordinary,
            'granted_by_integration_key_id' => AuditClass::Ordinary,
            'session_id' => AuditClass::Ordinary,
            'note' => AuditClass::Ordinary,
            'granted_at' => AuditClass::Ordinary,
            'period_starts_on' => AuditClass::Ordinary,
            'unmet_requirements' => AuditClass::Ordinary,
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
            'certification_holding_id' => AuditReference::toRecord(CertificationHolding::class),
            'granted_by_person_id' => AuditReference::toRecord(Person::class),
            'granted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'session_id' => AuditReference::toRecord(Session::class),
        ];
    }

    /**
     * The trail names a grant through the holding it grants (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'certification_holding_id';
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
            'certification_holding_id' => 'integer',
            'method' => GrantMethod::class,
            'granted_by_person_id' => 'integer',
            'granted_by_integration_key_id' => 'integer',
            'session_id' => 'integer',
            'granted_at' => 'immutable_datetime',
            'unmet_requirements' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
