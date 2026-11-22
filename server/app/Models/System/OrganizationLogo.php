<?php

declare(strict_types=1);

namespace App\Models\System;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\System\OrganizationLogos;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The organization's logo (docs/design.md OPS-9, SEC-17): the record the picture belongs to, kept through
 * the stored files under the purpose {@see OrganizationLogos::PURPOSE}, and drawn in every page's header
 * and on the sign-in pages. There is at most one. Its bytes never change under its id: a logo set in place
 * of another is a new record, and the earlier one is removed, its file first ({@see OrganizationLogos::set()}).
 * It is no person's, and is given to anyone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $width Its width in pixels, as its header gave it.
 * @property int $height Its height in pixels, as its header gave it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('organization_logos')]
#[Fillable(['width', 'height'])]
final class OrganizationLogo extends Model implements AuditedRecord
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
            'width' => AuditClass::Ordinary,
            'height' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: none.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [];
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
            'width' => 'integer',
            'height' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
