<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Http\Resources\Messages\NotificationTextConsent;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Notifications\TextConsentRepository;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's consent to be sent texts (docs/design.md MSG-9): the number it was given at, as its digits,
 * the wording shown with its version, where and when, and when and how it was withdrawn. It is evidence:
 * a consent given again is a new row, and a withdrawal sets the end and changes nothing else. A person
 * has at most one that is not withdrawn. Made and withdrawn only through {@see TextConsentRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property string $phone The number consented at: its digits, with a leading plus where it had one.
 * @property string $wording The wording shown, as it was shown.
 * @property string $wording_version The version of the wording shown.
 * @property NotificationTextConsentPlace $place
 * @property CarbonImmutable $given_at
 * @property ?CarbonImmutable $withdrawn_at
 * @property ?NotificationTextConsentEnding $ending
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('text_consents')]
#[Fillable(['person_id', 'phone', 'wording', 'wording_version', 'place', 'given_at', 'withdrawn_at', 'ending'])]
final class TextConsent extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the number is a contact detail of the person, kept apart.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'phone' => AuditClass::Sensitive,
            'wording' => AuditClass::Ordinary,
            'wording_version' => AuditClass::Ordinary,
            'place' => AuditClass::Ordinary,
            'given_at' => AuditClass::Ordinary,
            'withdrawn_at' => AuditClass::Ordinary,
            'ending' => AuditClass::Ordinary,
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
     * The trail names a consent to text messages through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The number is a field of the person, read in the trail by whoever may see it on the consent today
     * (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['phone' => [new PersonField(NotificationTextConsent::class, 'phone')]], 'person_id');
    }

    /**
     * The row key of the person whose consent it is.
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
            'place' => NotificationTextConsentPlace::class,
            'ending' => NotificationTextConsentEnding::class,
            'given_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
