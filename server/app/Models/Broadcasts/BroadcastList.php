<?php

declare(strict_types=1);

namespace App\Models\Broadcasts;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\MailingLists\MailingList;
use App\Models\People\WritesMoments;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One mailing list a broadcast goes to (docs/design.md MSG-4). Made and removed only through {@see BroadcastRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $broadcast_id
 * @property int $mailing_list_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('broadcast_lists')]
#[Fillable(['broadcast_id', 'mailing_list_id'])]
final class BroadcastList extends Model implements AuditedRecord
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
            'broadcast_id' => AuditClass::Ordinary,
            'mailing_list_id' => AuditClass::Ordinary,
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
            'broadcast_id' => AuditReference::toRecord(Broadcast::class),
            'mailing_list_id' => AuditReference::toRecord(MailingList::class),
        ];
    }

    /**
     * The trail names a mailing list of a broadcast through its broadcast (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'broadcast_id';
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
            'broadcast_id' => 'integer',
            'mailing_list_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
