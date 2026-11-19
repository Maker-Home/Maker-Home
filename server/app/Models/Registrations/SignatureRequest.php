<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequests;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A signature request (docs/design.md AGR-6): an ask that a person waiting on the waiver at a class's
 * check-in sign it on their own phone, made by the instructor's press. It names the waiting check-in, how
 * it reaches the person, who made it, the fingerprint of a code's secret, the address an email went to,
 * whether it was typed and the person it belongs to, and when it runs out. A code's secret is shown once
 * and never kept; an email's link keeps its own. Where it stands is worked out each time
 * ({@see SignatureRequests::statusesOf()}), never stored. One signature spends it. Written only through
 * {@see SignatureRequests} and {@see SignatureRequestEmails}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_check_in_id The check-in that waits on the waiver.
 * @property SignatureRequestDelivery $delivery How it reaches the person.
 * @property int $made_by_person_id The instructor or admin whose press made it.
 * @property ?string $secret_fingerprint The fingerprint of a code's secret; null for an email, whose link keeps its own.
 * @property ?string $sent_to_address The address an email went to; null for a code.
 * @property bool $address_typed Whether the sender typed the address an email went to; false for a code.
 * @property ?int $sent_to_person_id The person an email's link went to, the person waiting or a parent or guardian on record; null for a code and for a typed address.
 * @property CarbonImmutable $expires_at When it runs out.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('signature_requests')]
#[Fillable(['event_check_in_id', 'delivery', 'made_by_person_id', 'secret_fingerprint', 'sent_to_address', 'address_typed', 'sent_to_person_id', 'expires_at'])]
final class SignatureRequest extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['made_by_person_id', 'sent_to_person_id'];

    /**
     * Each column's audit class: the fingerprint of a secret is a secret, and an address is a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'event_check_in_id' => AuditClass::Ordinary,
            'delivery' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'secret_fingerprint' => AuditClass::Secret,
            'sent_to_address' => AuditClass::Sensitive,
            'address_typed' => AuditClass::Ordinary,
            'sent_to_person_id' => AuditClass::Ordinary,
            'expires_at' => AuditClass::Ordinary,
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
            'event_check_in_id' => AuditReference::toRecord(EventCheckIn::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'sent_to_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a signature request does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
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
            'event_check_in_id' => 'integer',
            'delivery' => SignatureRequestDelivery::class,
            'made_by_person_id' => 'integer',
            'address_typed' => 'boolean',
            'sent_to_person_id' => 'integer',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
