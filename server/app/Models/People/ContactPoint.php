<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\People\ContactPointType;
use App\Enums\People\SuppressionReason;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\PersonRecordService;
use App\Services\People\SignInAddressService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One way to reach a person (docs/design.md MEM-13, MSG-6): its type, the address, whether messages
 * go to it, whether it is the person's sign-in address, when it was confirmed and why it stopped
 * working, if it did. Made and changed only through {@see PersonRecordService} and
 * {@see SignInAddressService}.
 *
 * The database holds the rules of D124 and MEM-20: a person has at most one sign-in address, it is an
 * email address, and no two points that are sign-in addresses share an address ignoring case. A person
 * has at most one point of each type that messages go to. Whether a point works is derived: it works
 * while it has no reason to say otherwise.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property ContactPointType $type
 * @property string $value The address or number, as given.
 * @property bool $for_messages Whether messages of its type go to it.
 * @property bool $for_sign_in Whether the person signs in with it.
 * @property ?CarbonImmutable $confirmed_at When the person proved they receive at it.
 * @property ?SuppressionReason $suppression_reason Why it no longer works; null while it does.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('contact_points')]
#[Fillable(['person_id', 'type', 'value', 'for_messages', 'for_sign_in', 'confirmed_at', 'suppression_reason'])]
final class ContactPoint extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the address is a contact detail, so sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'value' => AuditClass::Sensitive,
            'for_messages' => AuditClass::Ordinary,
            'for_sign_in' => AuditClass::Ordinary,
            'confirmed_at' => AuditClass::Ordinary,
            'suppression_reason' => AuditClass::Ordinary,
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
     * The trail names a contact detail through its person, never by its value (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The address is a field of the person the point belongs to, read in the trail by whoever may see it
     * wherever an answer carried it at that entry: as one of the ways to reach them and, where the point
     * was the sign-in address then, as that too (AUD-7, AUD-9). A phone number, or an address not for
     * signing in, is read by whoever may see the person's profile.
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            ['value' => [new PersonField(PersonResource::class, 'contactPoints'), new PersonField(PersonResource::class, 'signInAddress', onlyWhere: 'for_sign_in')]],
            'person_id',
        );
    }

    /**
     * Whether messages sent to it can be expected to arrive.
     */
    public function works(): bool
    {
        return $this->suppression_reason === null;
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
            'type' => ContactPointType::class,
            'for_messages' => 'boolean',
            'for_sign_in' => 'boolean',
            'confirmed_at' => 'immutable_datetime',
            'suppression_reason' => SuppressionReason::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
