<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A record that exists only for the audit path's tests: one column of each audit class, and the
 * usual public id and timestamps. Its table is made by {@see AuditTestTables}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?string $contact_email
 * @property ?string $secret_hash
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
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }
}
