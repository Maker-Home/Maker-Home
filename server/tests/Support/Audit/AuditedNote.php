<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Http\Resources\People\Person;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A record that belongs to an audited thing, for the audit reader's tests: its text is a field of the
 * thing it belongs to, as a contact point's address is a field of its person, so the trail reads it for
 * whichever thing it belonged to at each entry. Its table is made by {@see AuditTestTables}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $audited_thing_id
 * @property string $text
 */
#[Unguarded]
#[Table('audit_test_notes')]
final class AuditedNote extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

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
            'audited_thing_id' => AuditClass::Ordinary,
            'text' => AuditClass::Sensitive,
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
        return ['audited_thing_id' => AuditReference::toRecord(AuditedThing::class)];
    }

    /**
     * The trail names a note through the thing it is written on, for the name reader's tests (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'audited_thing_id';
    }

    /**
     * The text is a field of the thing the note belongs to.
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['text' => [new PersonField(Person::class, 'email')]], 'audited_thing_id');
    }
}
