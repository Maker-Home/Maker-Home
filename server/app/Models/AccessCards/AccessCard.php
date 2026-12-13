<?php

declare(strict_types=1);

namespace App\Models\AccessCards;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Imports\ImportLink;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\AccessCards\AccessCards;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One assignment of an access card to one person (docs/design.md ACC-6, ACC-18, D195): the name it is
 * listed by, the card's number as a keyed digest and encrypted, the import source's record that brought it
 * where one did, and, once unassigned, when it was. When it
 * was assigned is when the row was made. The number is a secret to the audit trail, which records that it
 * was set and never its value (AUD-9), and no answer shows it. An unassigned row is never assigned again: a
 * card handed back is a new row. Written only through {@see AccessCards}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property string $name What it is listed by.
 * @property string $number_digest The number's keyed digest, in hexadecimal.
 * @property string $encrypted_number The number, encrypted under the keyring.
 * @property ?CarbonImmutable $unassigned_at When it stopped being the person's; null while it is.
 * @property ?int $assigned_by_person_id Who assigned it; null for a card assigned with no person calling, or before this was kept.
 * @property ?int $assigned_by_integration_key_id The integration key that assigned it, where a key called alone; null otherwise.
 * @property ?int $import_link_id The link of the import source's record that brought it; null for a card assigned here.
 * @property ?string $import_field The import's field of that record its number was in; null for a card assigned here.
 * @property CarbonImmutable $created_at When it was assigned.
 * @property CarbonImmutable $updated_at
 */
#[Table('access_cards')]
#[Fillable(['person_id', 'name', 'number_digest', 'encrypted_number', 'unassigned_at', 'assigned_by_person_id', 'assigned_by_integration_key_id', 'import_link_id', 'import_field'])]
#[Hidden(['number_digest', 'encrypted_number'])]
final class AccessCard extends Model implements AuditedRecord, RecordOfPerson, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the number's two forms are secrets, and the rest is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'number_digest' => AuditClass::Secret,
            'encrypted_number' => AuditClass::Secret,
            'unassigned_at' => AuditClass::Ordinary,
            'assigned_by_person_id' => AuditClass::Ordinary,
            'assigned_by_integration_key_id' => AuditClass::Ordinary,
            'import_link_id' => AuditClass::Ordinary,
            'import_field' => AuditClass::Ordinary,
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
            'assigned_by_person_id' => AuditReference::toRecord(Person::class),
            'assigned_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'import_link_id' => AuditReference::toRecord(ImportLink::class),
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
     * Whether it is the person's at a moment: assigned by then, and not unassigned by then.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function assignedAt(\DateTimeImmutable $at): bool
    {
        return $this->created_at <= $at && ($this->unassigned_at === null || $this->unassigned_at > $at);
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
            'assigned_by_person_id' => 'integer',
            'assigned_by_integration_key_id' => 'integer',
            'import_link_id' => 'integer',
            'unassigned_at' => 'immutable_datetime',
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
     * The name a reference gives it: the name it is listed by.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
