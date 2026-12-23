<?php

declare(strict_types=1);

namespace App\Models\Announcements;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Announcements\PinSync;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One stretch in which the system holds a pinned destination (MSG-12): the message transport and its own id
 * for the destination, the most characters the destination holds as listed when the stretch began, the text
 * the destination held before, the text last handed to the transport, the text the transport answered it
 * then held, the text being handed while its answer is not kept, when a person was found to have changed
 * it, when and why it failed, and when the stretch ended. At most one stretch of a destination is open. What
 * the destination should hold is worked out, never kept. Made and changed only by {@see PinSync}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The message transport.
 * @property string $destination The transport's own id for the destination.
 * @property ?int $most The most characters the destination holds; null where the stretch failed before it was
 *                      listed.
 * @property ?string $held_before What the destination held when the stretch began; null where it failed before
 *                                it was read.
 * @property ?string $written_text The text last handed to the transport; null before the first write.
 * @property ?string $shown_text The text the transport answered the destination held at the last read or write.
 * @property ?string $pending_text The text handed to the transport at a write whose answer is not kept yet; null
 *                                 where none is.
 * @property ?CarbonImmutable $left_changed_at When a person was found to have changed the destination, which
 *                                             leaves it alone.
 * @property ?CarbonImmutable $failed_at When the transport refused the destination for good.
 * @property ?string $failure_reason Why, in the transport's words; set exactly where it failed.
 * @property ?CarbonImmutable $ended_at When the stretch ended.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('pinned_destinations')]
#[Fillable(['plugin_id', 'destination', 'most', 'held_before', 'written_text', 'shown_text', 'pending_text', 'left_changed_at', 'failed_at', 'failure_reason', 'ended_at'])]
final class PinnedDestination extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The texts of the destination are other people's text, a channel's description
     * that its members wrote, so an entry records that they changed and never what they hold.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'destination' => AuditClass::Ordinary,
            'most' => AuditClass::Ordinary,
            'held_before' => AuditClass::Secret,
            'written_text' => AuditClass::Secret,
            'shown_text' => AuditClass::Secret,
            'pending_text' => AuditClass::Secret,
            'left_changed_at' => AuditClass::Ordinary,
            'failed_at' => AuditClass::Ordinary,
            'failure_reason' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The trail names a pinned destination through its plugin (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'plugin_id';
    }

    /**
     * Whether nothing more is written to the destination in this stretch: a person changed it, or it failed.
     */
    public function isLeft(): bool
    {
        return $this->left_changed_at !== null || $this->failed_at !== null;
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
            'plugin_id' => 'integer',
            'most' => 'integer',
            'left_changed_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
