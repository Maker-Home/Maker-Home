<?php

declare(strict_types=1);

namespace App\Models\Access;

use App\Contracts\AuditedRecord;
use App\Enums\Access\ToolSessionEndReason;
use App\Enums\Access\ToolSessionMode;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Tools\Tool;
use App\Services\Access\ToolSessions;
use App\Support\Access\ToolSessionState;
use App\Support\Audit\AuditReference;
use App\Support\People\PersonMerge;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A session at a tool (docs/design.md ACC-9, ACC-8, ACC-24): opened by an allowed access check from
 * hardware located at the tool, for the person the credential belonged to, by the hardware's key. It keeps
 * the mode copied from the tool then, when it started, the limit it ends by, and, once an end is heard,
 * when it ended, why, when the end was heard and the access record of a scan that ended it. It never holds
 * what was scanned, nor anything worked out from it, nor how long it ran or whether it is open: those are
 * worked out from its start and its ends at each read ({@see ToolSessionState}). It is
 * personal data, read through the access record's permission. Written only through {@see ToolSessions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tool_id The tool.
 * @property int $person_id The person it is for.
 * @property int $integration_key_id The key that opened it, and so its hardware.
 * @property int $opened_by_access_record_id The allowed check that opened it.
 * @property ToolSessionMode $mode How it runs, copied from the tool at opening.
 * @property CarbonImmutable $started_at When it started.
 * @property CarbonImmutable $ends_by The limit: when it ends where no end is heard first.
 * @property ?CarbonImmutable $ended_at When it ended, as heard; null until an end is heard.
 * @property ?ToolSessionEndReason $end_reason Why it ended, as heard; null until an end is heard.
 * @property ?CarbonImmutable $end_reported_at When the end was heard; null until it is.
 * @property ?int $ended_by_access_record_id The check of a scan that ended it; null for every other end, and until one is heard.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('tool_sessions')]
#[Fillable(['tool_id', 'person_id', 'integration_key_id', 'opened_by_access_record_id', 'mode', 'started_at', 'ends_by', 'ended_at', 'end_reason', 'end_reported_at', 'ended_by_access_record_id'])]
final class ToolSession extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Nothing of the row is a secret. Who used a tool and when are read through
     * the sessions' own list alone, which asks the access record's permission, a recent reauthentication
     * and the steward's limit, and records each person it names as read: so the person and the tool are
     * sensitive, as they are on the access record. The rest is ordinary: the key that opened it is the
     * entry's actor already.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'tool_id' => AuditClass::Sensitive,
            'person_id' => AuditClass::Sensitive,
            'integration_key_id' => AuditClass::Ordinary,
            'opened_by_access_record_id' => AuditClass::Ordinary,
            'mode' => AuditClass::Ordinary,
            'started_at' => AuditClass::Ordinary,
            'ends_by' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
            'end_reason' => AuditClass::Ordinary,
            'end_reported_at' => AuditClass::Ordinary,
            'ended_by_access_record_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the tool, the person, the key that opened it, and the checks
     * that opened and ended it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'tool_id' => AuditReference::toRecord(Tool::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'opened_by_access_record_id' => AuditReference::toRecord(AccessRecord::class),
            'ended_by_access_record_id' => AuditReference::toRecord(AccessRecord::class),
        ];
    }

    /**
     * The trail names a tool session through the key that asked, never its person or its place, which are sensitive (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'integration_key_id';
    }

    /**
     * The column that names a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    public static function personColumns(): array
    {
        return ['person_id'];
    }

    /**
     * Move the column that names the person a merge merges away to the person it keeps (MEM-14), and save
     * the row through the audit path. Nothing else of the row changes.
     *
     * @param  string  $column  One of {@see personColumns()}.
     * @param  PersonMerge  $merge  The merge under way.
     *
     * @throws \LogicException When the column names no person, or names someone other than the person the
     *                         merge merges away.
     */
    public function movePersonReference(string $column, PersonMerge $merge): void
    {
        if (! in_array($column, self::personColumns(), true)) {
            throw new \LogicException("The column {$column} names no person, so a merge does not move it.");
        }
        if ($this->getOriginal($column) !== $merge->from->id) {
            throw new \LogicException("The column {$column} does not name the person this merge merges away, so the merge does not move it.");
        }
        $this->setAttribute($column, $merge->to->id);
        $this->save();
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
            'tool_id' => 'integer',
            'person_id' => 'integer',
            'integration_key_id' => 'integer',
            'opened_by_access_record_id' => 'integer',
            'ended_by_access_record_id' => 'integer',
            'mode' => ToolSessionMode::class,
            'end_reason' => ToolSessionEndReason::class,
            'started_at' => 'immutable_datetime',
            'ends_by' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'end_reported_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
