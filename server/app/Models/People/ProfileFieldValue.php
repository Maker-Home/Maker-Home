<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Http\Resources\People\PersonProfileFields;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\ProfileFields;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's value of a field the organization defines (docs/design.md MEM-13), and whether they chose to
 * show it in the website directory (DIR-1). A person has at most one value of a field; a value cleared is
 * removed. Written only through {@see ProfileFields}, but for a merge, which moves it through the
 * person profile part's holder of references.
 *
 * @property int $id
 * @property string $public_id
 * @property int $profile_field_id
 * @property int $person_id Whose value it is.
 * @property string|int|float|bool|list<string> $value The value in its field's type's JSON form: a string, a number, true or false, or a list of strings.
 * @property bool $shown_in_website_directory Whether the person chose to show it in the website directory.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('profile_field_values')]
#[Fillable(['profile_field_id', 'person_id', 'value', 'shown_in_website_directory'])]
final class ProfileFieldValue extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the value is what a person wrote of themselves, so sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'profile_field_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'value' => AuditClass::Sensitive,
            'shown_in_website_directory' => AuditClass::Ordinary,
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
            'profile_field_id' => AuditReference::toRecord(ProfileField::class),
            'person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The trail names a profile answer through its person, never by its value (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The value is a field of its person. Its class is its field's, which can change, so the trail shows
     * it only to a caller who sees every class a value can be answered in (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['value' => [
            new PersonField(PersonProfileFields::class, 'profileFields'),
            new PersonField(PersonProfileFields::class, 'adminFields'),
        ]], 'person_id');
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
            'profile_field_id' => 'integer',
            'person_id' => 'integer',
            'value' => 'json',
            'shown_in_website_directory' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
