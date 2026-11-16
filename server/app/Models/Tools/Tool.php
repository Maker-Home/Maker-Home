<?php

declare(strict_types=1);

namespace App\Models\Tools;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\HiddenOutsideLimits;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasOutOfServiceMark;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderShopLimit;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Shops\Shop;
use App\Services\Tools\Tools;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tool (docs/design.md ACC-29, ACC-12): a machine that people use and that access is controlled to,
 * such as a laser cutter, by the name an admin typed. It belongs to one shop or to none, and is under
 * that shop's limit; it stands in one area or in none; and it can be marked out of service. Hardware is
 * located at it. It is retired and never deleted, since the access record names it. Written only through
 * {@see Tools}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property ?int $shop_id The shop it belongs to; null for none.
 * @property ?int $area_id The area it stands in; null for none.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Shop $shop
 * @property-read ?Area $area
 */
#[Table('tools')]
#[Fillable(['name', 'shop_id', 'area_id', 'out_of_service_reason', 'out_of_service_since', 'out_of_service_by_person_id', 'retired_at'])]
final class Tool extends Model implements AuditedRecord, HiddenOutsideLimits
{
    use Audited;
    use HasOutOfServiceMark;
    use HasPublicId;
    use UnderShopLimit;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a tool is secret, and the person who marked it is named by
     * their row alone.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'shop_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'out_of_service_reason' => AuditClass::Ordinary,
            'out_of_service_since' => AuditClass::Ordinary,
            'out_of_service_by_person_id' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
            'shop_id' => AuditReference::toRecord(Shop::class),
            'area_id' => AuditReference::toRecord(Area::class),
            'out_of_service_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The shop it belongs to.
     *
     * @return BelongsTo<Shop, $this>
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * The area it stands in.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The public id of the shop it belongs to; null for none.
     */
    #[\Override]
    public function shopPublicId(): ?string
    {
        return $this->shop?->public_id;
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
            'shop_id' => 'integer',
            'area_id' => 'integer',
            'out_of_service_by_person_id' => 'integer',
            'out_of_service_since' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
