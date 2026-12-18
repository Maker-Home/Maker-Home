<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\People\SignInAddressService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * That a photo ID was seen before a person's sign-in address was changed for them (docs/design.md
 * MEM-21, D119): whose, what type of document, by whom, and when (`created_at`), with the one address it
 * allows that person to be given, whether the admin held the global admin permission, and when it
 * was used. No image and no number from the document is kept here. Made only through
 * {@see SignInAddressService}, which demands one for every change made for another person and lets each
 * allow one confirmation, of that address, while it is fresh.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person whose ID was seen.
 * @property string $id_type_seen The type of document, as the admin named it.
 * @property ?int $seen_by_person_id The admin who checked it against the person in front of them; null where an integration key recorded it.
 * @property ?int $seen_by_integration_key_id The integration key that recorded the check, where a key called alone; null where an admin did.
 * @property ?string $new_address The address it allows them to be given; null on a check made before checks named one, which allows nothing.
 * @property ?bool $by_system_admin Whether the admin held the global admin permission when they checked it.
 * @property ?CarbonImmutable $used_at When a confirmation used it, whatever came of it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('sign_in_address_checks')]
#[Fillable(['person_id', 'id_type_seen', 'seen_by_person_id', 'seen_by_integration_key_id', 'new_address', 'by_system_admin', 'used_at'])]
final class SignInAddressCheck extends Model implements AuditedRecord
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
            'id_type_seen' => AuditClass::Ordinary,
            'seen_by_person_id' => AuditClass::Ordinary,
            'seen_by_integration_key_id' => AuditClass::Ordinary,
            'new_address' => AuditClass::Sensitive,
            'by_system_admin' => AuditClass::Ordinary,
            'used_at' => AuditClass::Ordinary,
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
            'seen_by_person_id' => AuditReference::toRecord(Person::class),
            'seen_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a sign-in email confirmation through its person (AUD-7).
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
            'seen_by_person_id' => 'integer',
            'seen_by_integration_key_id' => 'integer',
            'by_system_admin' => 'boolean',
            'used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
