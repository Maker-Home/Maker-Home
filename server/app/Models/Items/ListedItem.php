<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Services\Items\ListedItems;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One item a program lists (docs/design.md EVT-45), at its place in the list: a Store item that goes with
 * it, such as spare blades or the tool used in the class. It belongs to a program, for every session of it,
 * and names an item once. Listing an
 * item sells nothing and holds nothing. Written only through {@see ListedItems}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $program_id
 * @property int $item_id
 * @property int $position Its place in the list, from 1.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('listed_items')]
#[Fillable(['program_id', 'item_id', 'position'])]
final class ListedItem extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of it is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'program_id' => AuditClass::Ordinary,
            'item_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the program, and the item it lists.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'program_id' => AuditReference::toRecord(Program::class),
            'item_id' => AuditReference::toRecord(Item::class),
        ];
    }

    /**
     * The trail names an extra service listed on a program through its program (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'program_id';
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
            'program_id' => 'integer',
            'item_id' => 'integer',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
