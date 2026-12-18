<?php

declare(strict_types=1);

namespace App\Models\Access;

use App\Contracts\AuditedRecord;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Registrations\SessionPass;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Services\Access\AccessCheck;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The record of one access check (docs/design.md ACC-13, ACC-14, SEC-8, LOG-3): who asked, what they
 * were doing, the person the credential belongs to or the person asked about if known, the credential's
 * type if one was shown, whether it was allowed, the reason and the moment. A check made with `ask` acted
 * on nothing, so what counts visits reads the checks made with `start` alone. An entry of the action
 * `unlock` is no check: it says a door was kept unlocked by itself for a session (EVT-39), written once for
 * each reader and span by the read of the reader's own state, with the key that read it, the area, the
 * session and until when, allowed, and no person, no type and no reason; nobody who came in is on it. It says what the server answered, never what a latch did. It never holds what was scanned,
 * nor anything worked out from it. A row is only ever added, and never changed or removed, but for a
 * merge moving the person it names (MEM-14). It is personal data, read by listAccessRecords alone.
 * Written only through {@see AccessCheck}, the unlock entry too.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $integration_key_id The key that asked; null where a signed-in admin asked.
 * @property AccessAction $action What the caller was doing: `start`, acting on the answer, or `ask`, acting on nothing; or `unlock`, a door kept unlocked by itself for a session.
 * @property ?int $person_id The person the credential belongs to, or the person asked about; null where the credential belongs to nobody on record.
 * @property ?AccessCredentialType $credential_type The type of credential; null where it belongs to nobody on record, and where a person was asked about.
 * @property bool $allowed Whether the check allowed; true on an unlock entry.
 * @property ?AccessReason $reason Why it refused, the reason a reader shows; null when it allowed.
 * @property CarbonImmutable $checked_at The moment the check was answered for.
 * @property ?int $tool_id The tool the hardware that asked was located at then, or the tool an ask named; null where it was not, or nothing located asked.
 * @property ?int $area_id The area the hardware that asked was located at then, or the area an ask named; null where it was not, or nothing located asked.
 * @property ?int $session_pass_id The session pass shown, which names its registration (EVT-37); null for every other credential.
 * @property bool $agreements_not_asked Whether the agreements the place requires were not asked, of a member who came from the import before the day they are asked for them (MIG-24); false for every other check.
 * @property ?string $rule_plugin The name of the plugin whose rule refused the check first, denying or failing (ACC-2 step 8); null where no rule refused it.
 * @property ?string $rule_code That rule's own reason code; null where it failed, and where no rule refused the check.
 * @property ?int $session_id The session a door or a tool was kept unlocked for, on an unlock entry alone; null on every check, and on an entry of an admin's unlock.
 * @property ?int $unlocked_by_person_id The person whose unlock by hand kept it unlocked, on an unlock entry alone (HW-16); null otherwise.
 * @property ?int $unlocked_by_integration_key_id The integration key whose unlock by hand kept it unlocked, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $unlocked_until The moment the door stops being kept unlocked, on an unlock entry alone; null on every check.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('access_records')]
#[Fillable(['integration_key_id', 'action', 'person_id', 'credential_type', 'allowed', 'reason', 'checked_at', 'tool_id', 'area_id', 'session_pass_id', 'agreements_not_asked', 'rule_plugin', 'rule_code', 'session_id', 'unlocked_until', 'unlocked_by_person_id', 'unlocked_by_integration_key_id'])]
final class AccessRecord extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Nothing of the row is a secret. Who came in and where are read through
     * the record's own operation alone, which asks its permission, a recent reauthentication and the
     * steward's limit (ACC-13): so the person, the class
     * pass that names them, the tool and the area are sensitive, kept apart from the entry, and since they
     * are no person's own fields the trail shows them to nobody. The rest is ordinary: the key that asked
     * is the entry's actor already, and so are the session a door was kept unlocked for and until when, which
     * name no person.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'integration_key_id' => AuditClass::Ordinary,
            'action' => AuditClass::Ordinary,
            'person_id' => AuditClass::Sensitive,
            'credential_type' => AuditClass::Ordinary,
            'allowed' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'checked_at' => AuditClass::Ordinary,
            'tool_id' => AuditClass::Sensitive,
            'area_id' => AuditClass::Sensitive,
            'session_pass_id' => AuditClass::Sensitive,
            'agreements_not_asked' => AuditClass::Ordinary,
            'rule_plugin' => AuditClass::Ordinary,
            'rule_code' => AuditClass::Ordinary,
            'session_id' => AuditClass::Ordinary,
            'unlocked_until' => AuditClass::Ordinary,
            'unlocked_by_person_id' => AuditClass::Ordinary,
            'unlocked_by_integration_key_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the key that asked, the person, where the hardware was, the session pass shown, and the session a door was kept unlocked for.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'tool_id' => AuditReference::toRecord(Tool::class),
            'area_id' => AuditReference::toRecord(Area::class),
            'session_pass_id' => AuditReference::toRecord(SessionPass::class),
            'session_id' => AuditReference::toRecord(Session::class),
            'unlocked_by_person_id' => AuditReference::toRecord(Person::class),
            'unlocked_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names an access record through the key that asked, never its person or its place, which are sensitive (AUD-7).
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
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id', 'unlocked_by_person_id'];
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
            'integration_key_id' => 'integer',
            'person_id' => 'integer',
            'tool_id' => 'integer',
            'area_id' => 'integer',
            'session_pass_id' => 'integer',
            'session_id' => 'integer',
            'unlocked_by_person_id' => 'integer',
            'unlocked_by_integration_key_id' => 'integer',
            'action' => AccessAction::class,
            'credential_type' => AccessCredentialType::class,
            'allowed' => 'boolean',
            'agreements_not_asked' => 'boolean',
            'reason' => AccessReason::class,
            'checked_at' => 'immutable_datetime',
            'unlocked_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
