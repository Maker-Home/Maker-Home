<?php

declare(strict_types=1);

namespace App\Models\Channels;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Channels\AutomaticChannels;
use App\Support\Audit\AuditReference;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An automatic channel (docs/design.md SLK-4, D96, D288): a channel at a chat transport, by the
 * transport's own id for it, with its name and whether it is private as the transport last gave them, and
 * the set of people it follows, with the plan or role the set names. Who is in the channel and who
 * qualifies are never kept here: each run asks the transport and the set (P6). Written only through
 * {@see AutomaticChannels}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The chat transport.
 * @property string $place The transport's own id for the channel.
 * @property string $name The channel's name, as the transport last gave it.
 * @property bool $private Whether only its members see it, as the transport last gave it.
 * @property PeopleSetKey $people_set The set of people it follows.
 * @property ?string $people_set_record The public id of the plan or role the set names; null for none.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('automatic_channels')]
#[Fillable(['plugin_id', 'place', 'name', 'private', 'people_set', 'people_set_record'])]
final class AutomaticChannel extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a channel is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'place' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'private' => AuditClass::Ordinary,
            'people_set' => AuditClass::Ordinary,
            'people_set_record' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The set of people it follows.
     */
    public function peopleSet(): PeopleSetChoice
    {
        return new PeopleSetChoice($this->people_set, $this->people_set_record);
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
            'private' => 'boolean',
            'people_set' => PeopleSetKey::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
