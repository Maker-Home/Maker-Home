<?php

declare(strict_types=1);

namespace App\Models\Documents;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Enums\AuditClass;
use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Documents\DocumentInMenuColumn;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentVersionPdfs;
use App\Support\Audit\AuditReference;
use App\Support\WebAddress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbered version of a document (docs/design.md CNT-4, CNT-7): its title, its body of plain text with
 * marks as the admin wrote it, and who made it. Who may read the document is the document's and no version's
 * ({@see Document}), but for a database whose migration that moves it there is pending, where each version
 * still keeps `audience_set` and `audience_record` and is written carrying them ({@see DocumentInMenuColumn}).
 * Every change to a document is a new version, one
 * more than the last, and the newest is the document as it stands. A version keeps how its body is drawn,
 * so it is always drawn as it was published: a version of an agreement is evidence of what was signed. A
 * version of an agreement may be given as a PDF, `body_format` `pdf`: its body is empty and its whole is its one
 * PDF file, kept by the files part under the purpose of {@see DocumentVersionPdfs} with the version as its owner,
 * written in the same transaction as the version, and never removed, since the version that owns it is kept as
 * written; it holds no column of its own, and its size and digest are read from the file's record. A version
 * that is a link, `body_format` `link`, has an empty body and keeps the web address it sends a person to,
 * `link_address`, as {@see WebAddress} reads it; every other version keeps none. A
 * version is kept as it was written: never changed, a person's details deleted included, but for a merge of two
 * people moving the person who made it to the person kept (MEM-14). It is never removed but by its own rule: a
 * version nobody has signed and that is not current may be deleted, with its files and its PDF, and a signed one
 * never is (AGR-1). Written and removed only through {@see DocumentRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $document_id
 * @property int $number From 1, one more than the version before.
 * @property string $title
 * @property string $body Plain text with marks, or text drawn as typed, its lines ended by a line feed.
 * @property DocumentBodyFormat $body_format How the body is drawn: with its marks, or exactly as typed; or `pdf`, a version given as a PDF, whose body is empty; or `link`, a link, whose body is empty.
 * @property ?string $link_address The web address of a link; null for every other version.
 * @property ?int $made_by_person_id The person who made it; null where an integration key or the system did.
 * @property ?int $made_by_integration_key_id The integration key that made it; null where a person or the system did.
 * @property ?string $sign_again_by `Y-m-d`, the day by which everyone who signed an earlier version of an agreement
 *                                  signs this one; null for none.
 * @property CarbonImmutable $created_at When it was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('document_versions')]
#[Fillable(['document_id', 'number', 'title', 'body', 'body_format', 'link_address', 'made_by_person_id', 'made_by_integration_key_id', 'sign_again_by'])]
final class DocumentVersion extends Model implements AgreementManagedRecord, AuditedRecord, CertificationStewardedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /** Whether the document a path names it on must be signed, as the path's resolver found it. */
    private bool $onAgreement = false;

    /** The document a path names it on, which says whose stewards write it; null for a version not named by a path. */
    private ?Document $namedOnDocument = null;

    /**
     * Whether the versions still keep the audience, as the database was last found by
     * {@see DocumentInMenuColumn}: true only while the migration that moves it onto the document is pending.
     */
    private static bool $keepsAudience = false;

    /**
     * Each column's audit class: nothing of a version is a person's. While the migration that moves the
     * audience onto the document is pending, the two columns of the audience a version still keeps are
     * declared too.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $pending = self::$keepsAudience ? [
            'audience_set' => AuditClass::Ordinary,
            'audience_record' => AuditClass::Ordinary,
        ] : [];

        return [
            ...$pending,
            'public_id' => AuditClass::Ordinary,
            'document_id' => AuditClass::Ordinary,
            'number' => AuditClass::Ordinary,
            'title' => AuditClass::Ordinary,
            'body' => AuditClass::Ordinary,
            'body_format' => AuditClass::Ordinary,
            'link_address' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
            'sign_again_by' => AuditClass::Ordinary,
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
            'document_id' => AuditReference::toRecord(Document::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Say whether the document a path names this version on must be signed, as the path is resolved, so that
     * whoever writes the document writes its versions, as deleting one asks (AGR-1).
     *
     * @param  bool  $onAgreement  Whether it must be signed.
     * @param  ?Document  $document  The document, which says whose stewards write it and so its versions.
     */
    public function namedOn(bool $onAgreement, ?Document $document = null): static
    {
        $this->onAgreement = $onAgreement;
        $this->namedOnDocument = $document;

        return $this;
    }

    /**
     * Whether the document a path names it on must be signed; false for a version not named by a path.
     */
    #[\Override]
    public function mustBeSigned(): bool
    {
        return $this->onAgreement;
    }

    /**
     * The certifications whose stewards write the document a path names it on; none for a version not named by a
     * path.
     *
     * @return list<object>
     */
    #[\Override]
    public function stewardCertifications(): array
    {
        return $this->namedOnDocument?->stewardCertifications() ?? [];
    }

    /**
     * A version may be removed by its own rule: one nobody has signed and that is not current (AGR-1), which
     * {@see DocumentRepository} checks under the document's lock. It stands in place of the trait's answer, which is no.
     */
    public static function removableUnderRule(): bool
    {
        return true;
    }

    /**
     * Say whether the versions still keep the audience, as {@see DocumentInMenuColumn} finds the database, so
     * that a version written while the migration is pending declares the two columns it is written with.
     *
     * @param  bool  $keeps  Whether they keep it.
     */
    public static function keepsAudience(bool $keeps): void
    {
        self::$keepsAudience = $keeps;
    }

    /**
     * The column that names a person, which a merge alone moves (MEM-14): who made it.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['made_by_person_id'];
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
            'document_id' => 'integer',
            'number' => 'integer',
            'body_format' => DocumentBodyFormat::class,
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
