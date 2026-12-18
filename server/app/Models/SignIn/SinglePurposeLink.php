<?php

declare(strict_types=1);

namespace App\Models\SignIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A single-purpose link sent in a message (docs/design.md SEC-32, API-19, R56): made and exchanged only
 * through {@see SinglePurposeLinkService}.
 *
 * It is of one type, for one record of that type's subject, named by the record's public id, and was
 * sent to a person or to an address that belongs to no person on record. It keeps the fingerprint of its
 * secret and never the secret, which lives only in the message it went out in, and the end its type's
 * setting gave it. Nothing about it is ever changed but the person it names, which a merge moves: whether
 * it still works is derived when it is exchanged.
 *
 * @property int $id
 * @property string $public_id
 * @property SinglePurposeLinkType $type
 * @property string $subject The public id of the record it is for, of the type's subject.
 * @property ?int $person_id The person it was sent to; null where it went to an address alone.
 * @property ?string $address The address it was sent to, where that belongs to no person on record.
 * @property string $fingerprint The SHA-256 of the secret, in hexadecimal.
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('single_purpose_links')]
#[Fillable(['type', 'subject', 'person_id', 'address', 'fingerprint', 'expires_at'])]
final class SinglePurposeLink extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the fingerprint is a secret's, and the address is a person's way of
     * being reached.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'subject' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'address' => AuditClass::Sensitive,
            'fingerprint' => AuditClass::Secret,
            'expires_at' => AuditClass::Ordinary,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names an emailed link through its person (AUD-7).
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
            'type' => SinglePurposeLinkType::class,
            'person_id' => 'integer',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
