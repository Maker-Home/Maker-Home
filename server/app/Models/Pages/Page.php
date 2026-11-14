<?php

declare(strict_types=1);

namespace App\Models\Pages;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Pages\PageBook;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A page an admin writes for an audience (docs/design.md CNT-1, CNT-4): its id, and the moment it was
 * retired. What it says and who it is for are in its numbered versions ({@see PageVersion}), the newest of
 * which is the page as it stands; its files are {@see PageFile}s. A retired page is kept with its versions
 * and shown to nobody but the admins who manage pages. Written only through {@see PageBook}.
 *
 * @property int $id
 * @property string $public_id
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is shown.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('pages')]
#[Fillable(['retired_at'])]
final class Page extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a page is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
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
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
