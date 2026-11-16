<?php

declare(strict_types=1);

namespace App\Models\Areas;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\HiddenOutsideLimits;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasOutOfServiceMark;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderShopLimit;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Shops\Shop;
use App\Services\Areas\Areas;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An area (docs/design.md ACC-29, ACC-12): a room, a door or a zone that access is controlled to, by
 * the name an admin typed. It belongs to one shop or to none, and is under that shop's limit; it is
 * marked where it is an outside door of the building; and it can be marked out of service. Hardware is
 * located at it, and tools stand in it. It is retired and never deleted, since the access record names
 * it. Written only through {@see Areas}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property ?int $shop_id The shop it belongs to; null for none.
 * @property bool $outside_door Whether it is an outside door of the building.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Shop $shop
 */
#[Table('areas')]
#[Fillable(['name', 'shop_id', 'outside_door', 'out_of_service_reason', 'out_of_service_since', 'out_of_service_by_person_id', 'retired_at'])]
final class Area extends Model implements AuditedRecord, HiddenOutsideLimits
{
    use Audited;
    use HasOutOfServiceMark;
    use HasPublicId;
    use UnderShopLimit;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of an area is secret, and the person who marked it is named by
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
            'outside_door' => AuditClass::Ordinary,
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
            'outside_door' => 'boolean',
            'out_of_service_by_person_id' => 'integer',
            'out_of_service_since' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
