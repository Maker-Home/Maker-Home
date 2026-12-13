<?php

declare(strict_types=1);

namespace App\Models\Agreements;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Documents\Document;
use App\Models\People\WritesMoments;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An agreement as it was kept before agreements became documents that must be signed (docs/design.md CNT-7,
 * OPS-11): a row of the old table `agreements`, which the migration that moves them into the documents
 * reads and its cleanup drops. It is kept only because committed migrations call it, and nothing outside
 * `database/migrations` uses it; a test fails a use from anywhere else. An agreement now is a
 * {@see Document} whose signing is on.
 *
 * @property int $id
 * @property string $public_id
 * @property string $key Chosen by an admin, lowerCamelCase, never changed.
 * @property string $name
 * @property ?string $holds_memberships_from `Y-m-d`; null for an agreement that holds no membership.
 * @property ?int $signature_lifetime_days Whole days a signature counts; null for one that never expires.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('agreements')]
#[Fillable(['key', 'name', 'holds_memberships_from', 'signature_lifetime_days'])]
final class Agreement extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of an agreement is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'key' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'holds_memberships_from' => AuditClass::Ordinary,
            'signature_lifetime_days' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The key names the agreement in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['key'];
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
            'signature_lifetime_days' => 'integer',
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
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
