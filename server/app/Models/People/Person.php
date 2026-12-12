<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Contracts\AuditedTogether;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\StatedAge;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\PersonRecordService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use App\Support\People\EmergencyContact;
use App\Support\People\PostalAddress;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One human the system knows (docs/design.md MEM-1): a member, a nonmember, an instructor or an admin
 * by what they hold, never by which table they are in. Made and changed only through
 * {@see PersonRecordService}.
 *
 * The public id is the person's one stable id (SSO-12): random, never reused, never the row key. The
 * ways to reach the person, the sign-in address among them, are {@see ContactPoint} rows. The age and
 * the age band are derived from the date of birth when asked, never stored (AGE-1). A person merged
 * into another keeps their row and their history, names the person kept in `merged_into_person_id`,
 * and is found by no lookup again (MEM-14). The row is never deleted. The two names, the date of birth and
 * every contact detail are sensitive in the trail, kept apart from the entries so they can be removed
 * when the person's details are (AUD-8, AUD-9, SEC-5).
 *
 * @property int $id
 * @property string $public_id
 * @property string $display_name The name other people see, one line of free text; a copy of the legal name until the person changes it (MEM-13).
 * @property string $legal_name The name as the person's government ID shows it, one line of free text.
 * @property ?string $legal_name_change_reason Why the legal name last changed, as the admin who changed it said; null where no reason was given. Written with every change of the legal name, so each change's audit entry holds its own, and given by no answer.
 * @property ?string $date_of_birth The day of birth, `Y-m-d`.
 * @property ?string $stated_age The age the person was said to be where no date of birth is known, a {@see StatedAge}; null where none was said. Read by statedAge(), which answers null while its migration is pending.
 * @property ?string $postal_line_1
 * @property ?string $postal_line_2
 * @property ?string $postal_line_3
 * @property ?string $postal_city
 * @property ?string $postal_region
 * @property ?string $postal_code
 * @property ?string $postal_country The ISO 3166 two-letter code.
 * @property ?string $emergency_contact_name
 * @property ?string $emergency_contact_phone
 * @property ?string $emergency_contact_relationship
 * @property ?int $merged_into_person_id The person this one was merged into; null while it stands.
 * @property bool $use_gravatar Whether their Gravatar is looked up and shown where they gave no photo, their own switch (MEM-13).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('people')]
#[Fillable([
    'display_name', 'legal_name', 'legal_name_change_reason', 'date_of_birth', 'stated_age',
    'postal_line_1', 'postal_line_2', 'postal_line_3', 'postal_city', 'postal_region', 'postal_code', 'postal_country',
    'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship',
    'merged_into_person_id',
])]
final class Person extends Model implements AuditedRecord, AuditedTogether, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns of the postal address, in the order they are given. */
    public const array POSTAL_COLUMNS = ['postal_line_1', 'postal_line_2', 'postal_line_3', 'postal_city', 'postal_region', 'postal_code', 'postal_country'];

    /** The columns of the emergency contact. */
    public const array EMERGENCY_COLUMNS = ['emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship'];

    /**
     * Each column's audit class: the two names, the date of birth, the age stated in its place and every
     * contact detail are sensitive (AUD-9), so none of them is held inside an entry where a removal cannot reach it.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [
            'public_id' => AuditClass::Ordinary,
            'display_name' => AuditClass::Sensitive,
            'legal_name' => AuditClass::Sensitive,
            'legal_name_change_reason' => AuditClass::Sensitive,
            'date_of_birth' => AuditClass::Sensitive,
            'stated_age' => AuditClass::Sensitive,
            'merged_into_person_id' => AuditClass::Ordinary,
            'use_gravatar' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
        foreach ([...self::POSTAL_COLUMNS, ...self::EMERGENCY_COLUMNS] as $column) {
            $classes[$column] = AuditClass::Sensitive;
        }

        return $classes;
    }

    /**
     * Why the legal name changed is written in every entry that changes the legal name, so each change
     * holds its own reason, the same words as the last or not (MEM-13).
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public static function auditWrittenTogether(): array
    {
        return ['legal_name' => ['legal_name_change_reason']];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['merged_into_person_id' => AuditReference::toRecord(self::class)];
    }

    /**
     * Every sensitive column is a field of this person, read in the trail by whoever may see the field on
     * them: the legal name by its class and the display name by the same, why the legal name changed as the legal name is, the date of birth
     * and the age stated in its place by theirs, the postal address and the emergency contact by theirs (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        $fields = [
            // A display name is a mention in an answer; what it was before is read in the trail as the legal name is.
            'display_name' => [new PersonField(PersonResource::class, 'displayName', readAs: VisibilityClass::Profile)],
            'legal_name' => [new PersonField(PersonResource::class, 'legalName')],
            'legal_name_change_reason' => [new PersonField(PersonResource::class, 'legalName')],
            'date_of_birth' => [new PersonField(PersonResource::class, 'dateOfBirth')],
            'stated_age' => [new PersonField(PersonResource::class, 'statedAge')],
        ];
        foreach (self::POSTAL_COLUMNS as $column) {
            $fields[$column] = [new PersonField(PersonResource::class, 'postalAddress')];
        }
        foreach (self::EMERGENCY_COLUMNS as $column) {
            $fields[$column] = [new PersonField(PersonResource::class, 'emergencyContact')];
        }

        return new PersonFields($fields);
    }

    /**
     * The day of birth, at midnight UTC, or null when it is not recorded.
     */
    public function dateOfBirth(): ?CarbonImmutable
    {
        if ($this->date_of_birth === null) {
            return null;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->date_of_birth, 'UTC');

        return $day instanceof CarbonImmutable ? $day : null;
    }

    /**
     * The age the person was said to be where no date of birth is known; null where none was said, and
     * while the column's migration is pending, when the row has no such column.
     */
    public function statedAge(): ?StatedAge
    {
        $stated = $this->getAttribute('stated_age');

        return is_string($stated) ? StatedAge::tryFrom($stated) : null;
    }

    /**
     * The postal address, or null when none is recorded.
     */
    public function postalAddress(): ?PostalAddress
    {
        if ($this->postal_line_1 === null) {
            return null;
        }
        $lines = array_values(array_filter([$this->postal_line_1, $this->postal_line_2, $this->postal_line_3], static fn (?string $line): bool => $line !== null));

        return new PostalAddress($lines, (string) $this->postal_city, (string) $this->postal_region, (string) $this->postal_code, (string) $this->postal_country);
    }

    /**
     * The emergency contact, or null when none is recorded.
     */
    public function emergencyContact(): ?EmergencyContact
    {
        if ($this->emergency_contact_name === null) {
            return null;
        }

        return new EmergencyContact($this->emergency_contact_name, (string) $this->emergency_contact_phone, $this->emergency_contact_relationship);
    }

    /**
     * Whether the person was merged into another, so stands no longer.
     */
    public function isMerged(): bool
    {
        return $this->merged_into_person_id !== null;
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
            'merged_into_person_id' => 'integer',
            'use_gravatar' => 'boolean',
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
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->display_name;
    }
}
