<?php

declare(strict_types=1);

namespace App\Models\Shops;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\HiddenOutsideLimits;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderShopLimit;
use App\Models\People\WritesMoments;
use App\Services\Shops\Shops;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A shop (docs/design.md ACC-29, D109, D126): a named group of tools and areas that a shop steward is
 * responsible for, such as the wood shop, by the name an admin typed. A holding limited to a shop reaches
 * the shop itself, and its tools, its areas and the hardware there. It is retired and never deleted.
 * Written only through {@see Shops}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('shops')]
#[Fillable(['name', 'retired_at'])]
final class Shop extends Model implements AuditedRecord, HiddenOutsideLimits
{
    use Audited;
    use HasPublicId;
    use UnderShopLimit;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a shop is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * A shop is under a limit to itself.
     */
    #[\Override]
    public function shopPublicId(): string
    {
        return $this->public_id;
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
