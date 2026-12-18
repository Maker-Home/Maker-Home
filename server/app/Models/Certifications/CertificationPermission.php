<?php

declare(strict_types=1);

namespace App\Models\Certifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Permission;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One permission held by one certification, for every record or within its area or its program
 * (docs/design.md PRM-3, PRM-5), as a role holds one: a certification holds each at most once.
 *
 * The key is read as the text it was stored as and mapped to the catalogue when asked
 * ({@see catalogued()}), so a key the code has since renamed or removed is answered as none and never
 * stops a row from being read.
 *
 * @property int $id
 * @property string $public_id
 * @property int $certification_id The certification.
 * @property string $permission The permission's key, as it was stored.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('certification_permissions')]
#[Fillable(['certification_id', 'permission'])]
final class CertificationPermission extends Model implements AuditedRecord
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
            'certification_id' => AuditClass::Ordinary,
            'permission' => AuditClass::Ordinary,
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
        return ['certification_id' => AuditReference::toRecord(Certification::class)];
    }

    /**
     * The trail names a permission a certification gives through its certification (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'certification_id';
    }

    /**
     * The permission, as the catalogue holds it now; null for a key it no longer holds.
     */
    public function catalogued(): ?Permission
    {
        return Permission::tryFrom($this->permission);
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
            'certification_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
