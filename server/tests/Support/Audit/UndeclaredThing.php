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
 * A record whose table has a column, `nickname`, that the model declares no audit class for: what the
 * census and the save must both refuse.
 */
#[Unguarded]
#[Table('audit_test_undeclared')]
final class UndeclaredThing extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /**
     * Each column's audit class but one.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }
}
