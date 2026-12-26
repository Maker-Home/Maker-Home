<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentVersions;
use App\Services\Requirements\Requirements;
use App\Support\Api\CursorPager;
use App\Support\Api\InputRecords;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Documents\DocumentForAudience;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * The agreements, read from the documents (CNT-7, AGR-1, AGR-3, MEM-6): an agreement is a
 * document that must be signed, and its versions are the document's. This is where the agreements part
 * finds one, reads the version each stands at, and takes the lock a signature takes. Making one, turning
 * its signing on and publishing a version of it are the documents' own ({@see DocumentRepository}).
 *
 * An agreement that is retired asks nobody to sign: it is found here for no new signature, holds no
 * membership and no session asks it, while every version and signature of it is kept. A version of a
 * document that must be signed is published under the lock on its document that every write of a document
 * takes, which shuts out every signer, and a signature takes a lock on it shared with every other signer,
 * so a signature of the version that was current is never recorded after a newer one took effect, while
 * signers of one agreement pass each other and never wait on one another.
 */
final readonly class AgreementDocuments
{
    /**
     * The columns of a version read to know which it is and what it says: its number, its title and its body
     * with how the body is drawn, when it took effect and by when everyone must sign it again. An agreement's
     * text is short, and is what every reader of a version to sign shows.
     */
    public const array VERSION_DETAILS = ['id', 'public_id', 'document_id', 'number', 'title', 'body', 'body_format', 'created_at', 'sign_again_by'];

    /**
     * @param  ConnectionResolverInterface  $connections  Whether a transaction is open for a lock. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages a person's agreements.
     * @param  Requirements  $requirements  Which certification requires an agreement.
     * @param  AreaRequirements  $areaRequirements  Which area requires an agreement.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private Requirements $requirements,
        private AreaRequirements $areaRequirements,
    ) {}

    /**
     * An agreement that asks to be signed, by its document's public id: a document that must be signed and
     * is not retired; null for any other id.
     *
     * @param  string  $documentId  The id as it arrived.
     */
    public function find(string $documentId): ?Document
    {
        return Document::query()->where('public_id', $documentId)->where('signing', true)->whereNull('retired_at')->first();
    }

    /**
     * The agreements that ask to be signed, each a document that must be signed and is not retired, that are
     * required for any of some uses (AGR-4), in the order they were made, in one statement. Required for
     * membership is read from the day it holds memberships from, set or not, whoever it is for: which cover it
     * holds is {@see AgreementHolds}' alone, and whom it is asked of is {@see AskedAgreements}'.
     *
     * @param  AgreementRequiredFor  ...$uses  The uses; none reads nothing.
     * @return list<Document>
     */
    public function requiredFor(AgreementRequiredFor ...$uses): array
    {
        if ($uses === []) {
            return [];
        }
        $query = Document::query()->where('signing', true)->whereNull('retired_at')->where(static function (Builder $any) use ($uses): void {
            foreach ($uses as $use) {
                match ($use) {
                    AgreementRequiredFor::Membership => $any->orWhereNotNull('signing_holds_memberships_from'),
                    AgreementRequiredFor::Events => $any->orWhere('signing_required_for_events', true),
                    AgreementRequiredFor::Access => $any->orWhere('signing_required_for_access', true),
                };
            }
        });

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * The agreement an input field named, as the step that resolves input ids found it: a document that must be
     * signed and is not retired, or null for any other document.
     *
     * @param  InputRecords  $records  The records the input named.
     * @param  string  $field  The field's full path.
     */
    public function named(InputRecords $records, string $field): ?Document
    {
        $named = $records->records[$field] ?? null;
        $document = $named instanceof DocumentForAudience ? $named->document : $named;

        return $document instanceof Document && $document->mustBeSigned() && $document->retired_at === null ? $document : null;
    }

    /**
     * One version of an agreement by its number, or null.
     */
    public function findVersion(Document $agreement, int $number): ?DocumentVersion
    {
        return DocumentVersion::query()->where('document_id', $agreement->id)->where('number', $number)->first();
    }

    /**
     * The agreement a version is of.
     */
    public function agreementOf(DocumentVersion $version): Document
    {
        return $this->agreementsOf([$version])[$version->document_id] ?? throw (new ModelNotFoundException)->setModel(Document::class, [$version->document_id]);
    }

    /**
     * The agreements some versions are of, in one statement.
     *
     * @param  list<DocumentVersion>  $versions  The versions.
     * @return array<int, Document> By the agreements' row keys; one not on record is left out.
     */
    public function agreementsOf(array $versions): array
    {
        if ($versions === []) {
            return [];
        }
        $agreements = [];
        foreach (Document::query()->whereKey(array_values(array_unique(array_map(static fn (DocumentVersion $version): int => $version->document_id, $versions))))->get() as $agreement) {
            $agreements[$agreement->id] = $agreement;
        }

        return $agreements;
    }

    /**
     * The current version of each of some agreements, the one with the highest number, as
     * {@see VERSION_DETAILS} reads it, in one statement.
     *
     *
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, DocumentVersion> By the agreements' row keys.
     *
     * @throws \LogicException When an agreement has no version, which a document made here never lacks.
     */
    public function currentVersions(array $agreements): array
    {
        if ($agreements === []) {
            return [];
        }
        $ids = array_map(static fn (Document $agreement): int => $agreement->id, $agreements);
        $query = DocumentVersion::query()->whereIn('document_id', $ids);
        DocumentVersions::newest($query->getQuery());
        $current = [];
        foreach ($query->get(self::VERSION_DETAILS) as $version) {
            $current[$version->document_id] = $version;
        }
        foreach ($ids as $id) {
            if (! isset($current[$id])) {
                throw new \LogicException('A document is made with its first version.');
            }
        }

        return $current;
    }

    /**
     * Take the lock on an agreement that a signature takes, until the transaction ends, and give the document as
     * it stands under it: shared with every other signer, so none waits on another and two that sign two
     * agreements in opposite orders never deadlock, and shut out by every write of the document, a version
     * published, signing cleared or the document retired among them. The caller asks the row it is given
     * whether the document is still one to sign.
     *
     * @throws \LogicException When no transaction is open, where the lock would end at once.
     */
    public function lockToSign(Document $agreement): Document
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('An agreement is locked inside a transaction.');
        }

        return Document::query()->whereKey($agreement->id)->sharedLock()->firstOrFail();
    }

    /**
     * One page of a person's agreements, by the title of the version each stands at, then by when it was
     * made: every document that must be signed and is not retired that is asked of the person (AGR-4), and
     * every one the person has a signature of, so what they signed stays on their record. The agreements asked
     * are worked out before the page is read, so the page is full and counted.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  list<int>  $asked  The row keys of the agreements in use asked of the person ({@see AskedAgreements::inUseAskedOf()}).
     * @return Page<Document>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageFor(Person $person, PageRequest $page, array $asked): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Document::query()->join('document_versions', 'document_versions.document_id', '=', 'documents.id')
            ->select(['documents.*', 'document_versions.title as current_title'])
            ->where('documents.signing', true)
            ->where(static function (Builder $listed) use ($person, $asked): void {
                $listed->whereIn('documents.id', $asked)->orWhereExists(static function (QueryBuilder $signed) use ($person): void {
                    $signed->from('agreement_signatures')->join('document_versions as signed_versions', 'signed_versions.id', '=', 'agreement_signatures.document_version_id')
                        ->whereColumn('signed_versions.document_id', 'documents.id')->where('agreement_signatures.person_id', $person->id);
                });
            });
        DocumentVersions::newest($query->getQuery());

        /** @var Page<Document>|Refusal */
        return $this->pager->page($query->orderBy('current_title')->orderBy('documents.id'), $page);
    }

    /**
     * Whether a person signed a version, for themselves or as the guardian who signed for a child (CNT-7): the one
     * statement that opens a version to its signer for as long as the signature is on record, whoever the document
     * is for now.
     *
     * @param  PublicId  $personId  The person, by their public id.
     */
    public function signedBy(DocumentVersion $version, PublicId $personId): bool
    {
        return $this->connections->connection()->table('agreement_signatures')
            ->join('people', static function (JoinClause $signer): void {
                $signer->on('people.id', '=', 'agreement_signatures.person_id')->orOn('people.id', '=', 'agreement_signatures.guardian_person_id');
            })
            ->where('agreement_signatures.document_version_id', $version->id)
            ->where('people.public_id', $personId->value)
            ->exists();
    }

    /**
     * Whether anyone has signed a version, whatever has become of the signature since: a signature that ran out,
     * was voided or was given by a guardian is still a signature of it (AGR-1, AGR-2). A version so signed is never
     * deleted.
     */
    public function signedByAnyone(DocumentVersion $version): bool
    {
        return $this->connections->connection()->table('agreement_signatures')->where('document_version_id', $version->id)->exists();
    }

    /**
     * Which of some versions anyone has signed ({@see signedByAnyone()}), in one statement.
     *
     * @param  list<DocumentVersion>  $versions  The versions.
     * @return array<int, true> By the row keys of those signed.
     */
    public function signedAmong(array $versions): array
    {
        if ($versions === []) {
            return [];
        }
        $signed = [];
        foreach ($this->connections->connection()->table('agreement_signatures')->whereIn('document_version_id', array_map(static fn (DocumentVersion $version): int => $version->id, $versions))->distinct()->pluck('document_version_id') as $id) {
            $signed[(int) $id] = true;
        }

        return $signed;
    }

    /**
     * Why an agreement may not be retired now, or null where it may: it is required for membership, for classes
     * and events or for entering the building and using tools, or a certification not deleted or an area not
     * retired requires it (MEM-6, AGR-4, CERT-15, ACC-30, CNT-7). Retired, it would ask nobody, so a membership,
     * the sessions, the doors and tools, a certification or a place would stop asking it unseen.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     */
    public function refusalToRetire(Document $agreement): ?Refusal
    {
        if ($agreement->requiredFor() !== []) {
            return new Refusal(RefusalCode::DocumentInUse, 'You can\'t delete it while it\'s required for anything. Untick the boxes under Required for first.', 'The agreement is required for membership, for classes and events or for entering the building and using tools.');
        }

        return $this->refusalWhileRequired($agreement, 'You can\'t delete it while %s requires it. Take it off that certification\'s requirements first.', 'You can\'t delete it while %s requires it. Take it off that area\'s requirements first.');
    }

    /**
     * Why signing may not be cleared from an agreement now, or null where it may: a certification not deleted
     * or an area not retired requires it (AGR-4, CERT-15, ACC-30), since nobody could meet the requirement, and
     * the doors and the sessions held in that area would refuse everyone. An agreement required for membership, for
     * classes and events or for entering the building and using tools may be cleared: clearing its signing ends
     * what it is required for with it, so nothing is left asking it (CNT-7).
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     */
    public function refusalToClearSigning(Document $agreement): ?Refusal
    {
        return $this->refusalWhileRequired($agreement, 'You can\'t turn off signing while %s requires it. Take it off that certification\'s requirements first.', 'You can\'t turn off signing while %s requires it. Take it off that area\'s requirements first.');
    }

    /**
     * The refusal `documentInUse` while a certification not deleted requires an agreement, naming the first by
     * its name, or else while an area not retired lists it (ACC-30), naming the first area by its name, in the
     * words of the act refused; null where none does. It is read under the agreement's lock, which a write of a
     * list of requirements waits on.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     * @param  string  $words  The words a person reads, with `%s` where the certification's name goes.
     * @param  string  $areaWords  The words a person reads, with `%s` where the area's name goes.
     */
    private function refusalWhileRequired(Document $agreement, string $words, string $areaWords): ?Refusal
    {
        $certification = $this->requirements->firstRequiring($agreement);
        if ($certification !== null) {
            return new Refusal(RefusalCode::DocumentInUse, sprintf($words, $certification->name), 'A certification not deleted requires the agreement.');
        }
        $area = $this->areaRequirements->firstRequiring($agreement);

        return $area === null ? null : new Refusal(RefusalCode::DocumentInUse, sprintf($areaWords, $area->name), 'An area not retired requires the agreement.');
    }
}
