<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\Access\AccessCredentialType;
use App\Enums\AuditClass;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Documents\Document;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequestReferenceHolder;
use App\Services\Registrations\SignatureRequests;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A signature request (docs/design.md AGR-6, MEM-22): an ask that one person sign one agreement on their
 * own phone, made by a press: the instructor's, for a person waiting to sign at a session's check-in,
 * or that of an admin who brings a person on at onboarding, for a request made for the person, with no
 * check-in; or a scan at a check-in tablet, pointed at a class or not, also made for the person with no
 * check-in, which keeps the type of credential shown. It names the person and the agreement, the waiting check-in where there is one, how
 * it reaches the person, who made it, the fingerprint of a code's secret, the address an email went to,
 * whether it was typed and the person it belongs to, and when it runs out. A code's secret is shown once
 * and never kept; an email's link keeps its own. Where it stands is worked out each time
 * ({@see SignatureRequests::statusesOf()}), never stored. One signature spends it. Written only through
 * {@see SignatureRequests} and {@see SignatureRequestEmails}.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $check_in_id The check-in that waits to sign; null for a request made for a person, and for one whose check-in was removed, which has run out.
 * @property int $person_id The person asked to sign: for a check-in's request, the person of its registration.
 * @property int $document_id The document that must be signed that is asked: for a check-in's request, one of the documents its class asked of the person.
 * @property SignatureRequestDelivery $delivery How it reaches the person.
 * @property ?int $made_by_person_id The instructor or admin whose press made it.
 * @property ?int $made_by_integration_key_id The integration key that made it, where a key called alone; null otherwise.
 * @property ?string $secret_fingerprint The fingerprint of a code's secret; null for an email, whose link keeps its own.
 * @property ?string $sent_to_address The address an email went to; null for a code.
 * @property bool $address_typed Whether the sender typed the address an email went to; false for a code.
 * @property ?int $sent_to_person_id The person an email's link went to, the person waiting or a parent or guardian on record; null for a code and for a typed address.
 * @property ?AccessCredentialType $credential_type The type of credential shown at a check-in tablet to make it, a badge or a session pass, never the credential; null for every request made anywhere else.
 * @property CarbonImmutable $expires_at When it runs out.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('signature_requests')]
#[Fillable(['check_in_id', 'person_id', 'document_id', 'delivery', 'made_by_person_id', 'made_by_integration_key_id', 'secret_fingerprint', 'sent_to_address', 'address_typed', 'sent_to_person_id', 'credential_type', 'expires_at'])]
final class SignatureRequest extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * The columns that name a person, which a merge moves: `person_id` only for a check-in's request,
     * whose person follows its registration ({@see SignatureRequestReferenceHolder}).
     */
    public const array PERSON_COLUMNS = ['made_by_person_id', 'sent_to_person_id', 'person_id'];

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
            'check_in_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'document_id' => AuditClass::Ordinary,
            // The old reference, kept empty for new requests until the cleanup of the migration that moved
            // agreements into the documents drops it; nothing writes it.
            'agreement_id' => AuditClass::Ordinary,
            'delivery' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
            'secret_fingerprint' => AuditClass::Secret,
            'sent_to_address' => AuditClass::Sensitive,
            'address_typed' => AuditClass::Ordinary,
            'sent_to_person_id' => AuditClass::Ordinary,
            'credential_type' => AuditClass::Ordinary,
            'expires_at' => AuditClass::Ordinary,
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
            'check_in_id' => AuditReference::toRecord(CheckIn::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'document_id' => AuditReference::toRecord(Document::class),
            'agreement_id' => AuditReference::withheld(),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'sent_to_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The trail names a request to sign through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * Whether it was made for a person, with no check-in: at onboarding, or at a check-in tablet not pointed
     * at a class.
     */
    public function isForPerson(): bool
    {
        return $this->check_in_id === null;
    }

    /**
     * Whether it was made at a check-in tablet from a credential shown there: it keeps the type shown.
     */
    public function isMadeAtHardware(): bool
    {
        return $this->credential_type !== null;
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
            'check_in_id' => 'integer',
            'person_id' => 'integer',
            'document_id' => 'integer',
            'delivery' => SignatureRequestDelivery::class,
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'address_typed' => 'boolean',
            'sent_to_person_id' => 'integer',
            'credential_type' => AccessCredentialType::class,
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
