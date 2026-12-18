<?php

declare(strict_types=1);

namespace App\Models\Badges;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One phone enrolled for one person's badge (docs/design.md ACC-5, ACC-26, ACC-28): the name it is listed
 * by, the public key the phone made, the device the client named it for and, once revoked, when it was.
 * The phone keeps the private key, which no script can read; the server keeps the public key alone,
 * which verifies the phone's codes and is no secret. When it was last used is working state, kept apart.
 * A revoked enrollment is never brought back. Written only through {@see BadgeEnrollments}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property string $name What it is listed by.
 * @property string $public_key The phone's Ed25519 public key, 32 bytes in base64url with no padding.
 * @property ?string $device_id The client's stable id of the device it enrolled for; null where it named none.
 * @property ?CarbonImmutable $revoked_at When it stopped working; null while it works.
 * @property CarbonImmutable $created_at When it was enrolled.
 * @property CarbonImmutable $updated_at
 */
#[Table('badge_enrollments')]
#[Fillable(['person_id', 'name', 'public_key', 'device_id', 'revoked_at'])]
final class BadgeEnrollment extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The public key is no secret, and nor is the device id, a random id a
     * client chose that reaches only its person's own enrollments; it names no row, so the trail
     * withholds its value as it does any id of another system's ({@see auditReferences()}). The phone's name says something of its
     * owner, so it is sensitive (AUD-9); no answer gives it a visibility class, so its values in the
     * trail are shown to nobody (R159).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'name' => AuditClass::Sensitive,
            'public_key' => AuditClass::Ordinary,
            'device_id' => AuditClass::Ordinary,
            'revoked_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to. The device id is the client's own and names no record, so
     * it is withheld.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'person_id' => AuditReference::toRecord(Person::class),
            'device_id' => AuditReference::withheld(),
        ];
    }

    /**
     * The trail names a badge enrollment through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The row key of the person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
