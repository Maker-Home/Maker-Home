<?php

declare(strict_types=1);

namespace App\Models\PrintedCodes;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A printed code made for one person (docs/design.md ACC-4, D195): the label an admin typed, the
 * fingerprint of its text and, once revoked, when it was. Its text is kept nowhere: the fingerprint is a
 * secret to the audit trail, which records that it was set and never its value (AUD-9). A revoked code is
 * never brought back. Written only through {@see PrintedCodes}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property string $label What the admin called it.
 * @property string $fingerprint The SHA-256 of its whole text, in hexadecimal.
 * @property ?CarbonImmutable $revoked_at When it stopped working; null while it works.
 * @property CarbonImmutable $created_at When it was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('printed_codes')]
#[Fillable(['person_id', 'label', 'fingerprint', 'revoked_at'])]
final class PrintedCode extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the fingerprint is a secret, and the rest is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'label' => AuditClass::Ordinary,
            'fingerprint' => AuditClass::Secret,
            'revoked_at' => AuditClass::Ordinary,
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
        return [
            'person_id' => AuditReference::toRecord(Person::class),
        ];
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
     * Whether it works at a moment: made by then, and not revoked by then.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function worksAt(\DateTimeImmutable $at): bool
    {
        return $this->created_at <= $at && ($this->revoked_at === null || $this->revoked_at > $at);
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
