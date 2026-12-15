<?php

declare(strict_types=1);

namespace App\Models\Agreements;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\AuditClass;
use App\Http\Resources\Agreements\AgreementSignature as AgreementSignatureResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementSignatures;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A signature (docs/design.md AGR-2, AGR-8, CNT-7): the person it is for, the version of the document that
 * must be signed that was signed, where and when,
 * the name as signed, and, for a child, the guardian who signed, and the signature request it was given
 * through at a session's check-in (AGR-6), where it was, and, at a check-in tablet, the type of credential
 * shown and who had pointed the tablet, each copied once at signing (HW-11). The text signed is the document version's,
 * kept as it was. A signature is evidence: it is never changed and never removed, a person's other details
 * deleted included (SEC-5, D147); a merge alone moves the people it names. Written only through
 * {@see AgreementSignatures}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $document_version_id The version of the document signed.
 * @property int $person_id Whom it is for.
 * @property ?int $guardian_person_id The guardian who signed for a child; null where the person signed.
 * @property AgreementSigningPlace $place
 * @property string $name_as_signed
 * @property CarbonImmutable $signed_at
 * @property bool $signed_by_guardian_not_on_record Whether a parent or guardian not on record signed it for a person under 18, in the name as signed, through a signature request at a session's check-in; false for every other.
 * @property ?int $signature_request_id The signature request it was given through, at a session's check-in; null for one given any other way.
 * @property ?AccessCredentialType $credential_type At a check-in tablet, the type of credential the person's check-in was made by, never its code; null where none was shown, and at every other place.
 * @property ?int $pointed_by_person_id At a check-in tablet, who had pointed it at the class at the moment of signing; null where nobody on record had, and at every other place.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('agreement_signatures')]
#[Fillable(['document_version_id', 'person_id', 'guardian_person_id', 'place', 'name_as_signed', 'signed_at', 'signature_request_id', 'signed_by_guardian_not_on_record', 'credential_type', 'pointed_by_person_id'])]
final class AgreementSignature extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the name as signed is a person's name, kept apart.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'document_version_id' => AuditClass::Ordinary,
            // The old reference, kept empty for new signatures until the cleanup of the migration that moved
            // agreements into the documents drops it; nothing writes it.
            'agreement_version_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'guardian_person_id' => AuditClass::Ordinary,
            'place' => AuditClass::Ordinary,
            'name_as_signed' => AuditClass::Sensitive,
            'signed_at' => AuditClass::Ordinary,
            'signature_request_id' => AuditClass::Ordinary,
            'signed_by_guardian_not_on_record' => AuditClass::Ordinary,
            'credential_type' => AuditClass::Ordinary,
            'pointed_by_person_id' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the person it is for, the guardian, who is put in the
     * history of the person they signed as, the version, and who had pointed the tablet.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'document_version_id' => AuditReference::toRecord(DocumentVersion::class),
            'agreement_version_id' => AuditReference::withheld(),
            'person_id' => AuditReference::toRecord(Person::class),
            'guardian_person_id' => AuditReference::toOwner(Person::class),
            'signature_request_id' => AuditReference::toRecord(SignatureRequest::class),
            'pointed_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The name as signed is a field of the person it is for, read in the trail by whoever may see it on
     * the signature today (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['name_as_signed' => [new PersonField(AgreementSignatureResource::class, 'nameAsSigned')]], 'person_id');
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id', 'guardian_person_id', 'pointed_by_person_id'];
    }

    /**
     * The void that stops it counting, where a merge wrote one.
     *
     * @return HasOne<AgreementSignatureVoid, $this>
     */
    public function void(): HasOne
    {
        return $this->hasOne(AgreementSignatureVoid::class, 'agreement_signature_id');
    }

    /**
     * Who gave it (AGR-8): a guardian where one on record is named, or where it is marked as by a guardian
     * not on record; the person themselves otherwise. Read so while the mark's column is pending too, when
     * nothing is so marked.
     */
    public function signer(): AgreementSigner
    {
        return $this->guardian_person_id !== null || $this->getAttribute('signed_by_guardian_not_on_record') === true ? AgreementSigner::Guardian : AgreementSigner::Person;
    }

    /**
     * The row key of the person it belongs to: whom it is for.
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
            'document_version_id' => 'integer',
            'person_id' => 'integer',
            'guardian_person_id' => 'integer',
            'signature_request_id' => 'integer',
            'pointed_by_person_id' => 'integer',
            'credential_type' => AccessCredentialType::class,
            'signed_by_guardian_not_on_record' => 'boolean',
            'place' => AgreementSigningPlace::class,
            'signed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
