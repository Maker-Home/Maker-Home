<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Http\Resources\People\Person;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A record that exists only for the audit path's tests: one column of each audit class, and the
 * usual public id and timestamps, which are excluded without being declared. Its table is made by
 * {@see AuditTestTables}. It stands for a person of its own, whose contact email is answered as a
 * person's email is; a test that registers it with the person field records reads that email by the
 * class of a person's profile.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?string $contact_email
 * @property ?string $secret_hash
 * @property ?string $looked_up_at When something was last looked up for it: bookkeeping, excluded.
 */
#[Unguarded]
#[Table('audit_test_things')]
final class AuditedThing extends Model implements AuditedRecord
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
            'name' => AuditClass::Ordinary,
            'contact_email' => AuditClass::Sensitive,
            'secret_hash' => AuditClass::Secret,
            'looked_up_at' => AuditClass::Excluded,
        ];
    }

    /**
     * The contact email is the thing's own, as a person's email is a person's.
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['contact_email' => [new PersonField(Person::class, 'email')]]);
    }
}
