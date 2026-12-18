<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Items\ItemPictures;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A picture of an item of the Store (docs/design.md SVC-1, POR-20): the record the picture belongs to,
 * kept through the stored files under the purpose {@see ItemPictures::PURPOSE}. An item has at most six,
 * in an order; the first is the one the Store shows. Its bytes never change under its id: a picture is
 * added and removed, never replaced. The record is removed only after its file
 * ({@see ItemPictures::remove()}). It is no person's, and is given to whoever may read its item.
 *
 * @property int $id
 * @property string $public_id
 * @property int $item_id Whose picture it is.
 * @property int $position Its place in the item's order, from nought.
 * @property int $width Its width in pixels, as its header gave it.
 * @property int $height Its height in pixels, as its header gave it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('item_pictures')]
#[Fillable(['item_id', 'position', 'width', 'height'])]
final class ItemPicture extends Model implements AuditedRecord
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
            'item_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'width' => AuditClass::Ordinary,
            'height' => AuditClass::Ordinary,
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
        return ['item_id' => AuditReference::toRecord(Item::class)];
    }

    /**
     * The trail names a picture of an extra service through its extra service (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'item_id';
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
            'item_id' => 'integer',
            'position' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
