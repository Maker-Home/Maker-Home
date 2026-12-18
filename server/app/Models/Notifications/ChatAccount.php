<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Notifications\LinkedBy;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Notifications\ChatAccountService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's account at a chat transport (docs/design.md SLK-2, D149): one of their contact points, at
 * most one at each transport, with how it was tied to them. Made, changed and removed only through
 * {@see ChatAccountService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property int $plugin_id The chat transport.
 * @property string $account The transport's own id for the account.
 * @property LinkedBy $linked_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('chat_accounts')]
#[Fillable(['person_id', 'plugin_id', 'account', 'linked_by'])]
final class ChatAccount extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the account is a person's contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'account' => AuditClass::Sensitive,
            'linked_by' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The trail names the row through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The account is one of the person's contact points, read in the trail by whoever may see their
     * contact details today; it is never the sign-in address (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['account' => [new PersonField(PersonResource::class, 'contactPoints')]], 'person_id');
    }

    /**
     * The row key of the person whose account it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'person_id' => 'integer',
            'plugin_id' => 'integer',
            'linked_by' => LinkedBy::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
