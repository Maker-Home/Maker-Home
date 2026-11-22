<?php

declare(strict_types=1);

namespace App\Models\Announcements;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One persistent place an announcement was posted to (docs/design.md MSG-12): the message transport, its
 * own id for the place, the name it listed for the place at the post, which never follows a later rename,
 * and the holding the place was taken into for it, once the job that keeps the places first took it into
 * one. Fixed once posted, but for its holding.
 *
 * @property int $id
 * @property string $public_id
 * @property int $announcement_id
 * @property int $plugin_id The message transport.
 * @property string $place The transport's own id for the place.
 * @property string $name The name the transport listed for the place at the post.
 * @property ?int $holding_id The stretch in which the place showed it; null before one took it in.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('announcement_persistent_places')]
#[Fillable(['announcement_id', 'plugin_id', 'place', 'name', 'holding_id'])]
final class AnnouncementPersistentPlace extends Model implements AuditedRecord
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
            'announcement_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'place' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'holding_id' => AuditClass::Ordinary,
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
            'announcement_id' => AuditReference::toRecord(Announcement::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'holding_id' => AuditReference::toRecord(PersistentPlaceHolding::class),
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
            'announcement_id' => 'integer',
            'plugin_id' => 'integer',
            'holding_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
