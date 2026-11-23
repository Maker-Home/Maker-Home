<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentVersions;
use App\Services\Requirements\Requirements;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The agreements, read from the documents (docs/design.md CNT-7, AGR-1, AGR-3, MEM-6): an agreement is a
 * document that must be signed, and its versions are the document's. This is where the agreements part
 * finds one, reads the version each stands at, and takes the lock a signature takes. Making one, turning
 * its signing on and publishing a version of it are the documents' own ({@see DocumentBook}).
 *
 * An agreement that is retired asks nobody to sign: it is found here for no new signature, holds no
 * membership and no event asks it, while every version and signature of it is kept. A version of a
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
    public const array VERSION_FACTS = ['id', 'public_id', 'document_id', 'number', 'title', 'body', 'body_format', 'created_at', 'sign_again_by'];

    /**
     * @param  ConnectionResolverInterface  $connections  Whether a transaction is open for a lock. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages a person's agreements.
     * @param  SettingsReader  $settings  Which agreement events ask as the waiver.
     * @param  Requirements  $requirements  Which certification requires an agreement.
     * @param  AreaRequirements  $areaRequirements  Which area requires an agreement.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SettingsReader $settings,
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
     * One version of an agreement by its number, or null.
     *
     * @param  Document  $agreement  The agreement.
     * @param  int  $number  The number.
     */
    public function findVersion(Document $agreement, int $number): ?DocumentVersion
    {
        return DocumentVersion::query()->where('document_id', $agreement->id)->where('number', $number)->first();
    }

    /**
     * The agreement a version is of.
     *
     * @param  DocumentVersion  $version  The version.
     */
    public function agreementOf(DocumentVersion $version): Document
    {
        return Document::query()->whereKey($version->document_id)->firstOrFail();
    }

    /**
     * The current version of each of some agreements, the one with the highest number, as
     * {@see VERSION_FACTS} reads it, in one statement.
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
        foreach ($query->get(self::VERSION_FACTS) as $version) {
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
     * @param  Document  $agreement  The agreement.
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
     * made: every document that must be signed and is not retired, and every retired one the person has a
     * signature of, so what they signed stays on their record.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Document>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageFor(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Document::query()->join('document_versions', 'document_versions.document_id', '=', 'documents.id')
            ->select(['documents.*', 'document_versions.title as current_title'])
            ->where('documents.signing', true)
            ->where(static function (Builder $listed) use ($person): void {
                $listed->whereNull('documents.retired_at')->orWhereExists(static function (QueryBuilder $signed) use ($person): void {
                    $signed->from('agreement_signatures')->join('document_versions as signed_versions', 'signed_versions.id', '=', 'agreement_signatures.document_version_id')
                        ->whereColumn('signed_versions.document_id', 'documents.id')->where('agreement_signatures.person_id', $person->id);
                });
            });
        DocumentVersions::newest($query->getQuery());

        /** @var Page<Document>|Refusal */
        return $this->pager->page($query->orderBy('current_title')->orderBy('documents.id'), $page);
    }

    /**
     * Whether any signature names a version of a document, a voided one among them: a voided signature is
     * still the record that the text was signed.
     *
     * @param  Document  $document  The document.
     */
    public function hasSignatures(Document $document): bool
    {
        return AgreementSignature::query()->whereIn('document_version_id', DocumentVersion::query()->select('id')->where('document_id', $document->id))->exists();
    }

    /**
     * Why an agreement may not be retired now, or null where it may: it holds memberships, the setting that
     * names the waiver events ask names it, or a certification not deleted or an area not retired requires it
     * (MEM-6, AGR-4, CERT-15, ACC-30). Retired, it would ask nobody, so a membership, an event, a certification or
     * a place would stop asking it unseen.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     */
    public function refusalToRetire(Document $agreement): ?Refusal
    {
        return $this->refusalWhileAsked($agreement, 'You can\'t delete it while it holds memberships. Stop holding memberships first.', 'You can\'t delete it while events ask it as the waiver.')
            ?? $this->refusalWhileRequired($agreement, 'You can\'t delete it while %s requires it. Take it off that certification\'s requirements first.', 'You can\'t delete it while %s requires it. Take it off that area\'s requirements first.');
    }

    /**
     * Why signing may not be cleared from an agreement now, or null where it may: the setting that names the
     * waiver events ask names it (AGR-4). Cleared, it would be signed by nobody while the setting still named
     * it, and the doors, which ask the waiver, would refuse everyone. An agreement that holds memberships may be
     * cleared: clearing its signing ends the hold with it, so no membership is left waiting on it. Nor while a
     * certification not deleted or an area not retired requires it (CERT-15, ACC-30): nobody could meet the
     * requirement.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     */
    public function refusalToClearSigning(Document $agreement): ?Refusal
    {
        return $this->refusalAsTheWaiver($agreement, 'You can\'t turn off signing for the waiver. Choose another waiver in the registration settings first.')
            ?? $this->refusalWhileRequired($agreement, 'You can\'t turn off signing while %s requires it. Take it off that certification\'s requirements first.', 'You can\'t turn off signing while %s requires it. Take it off that area\'s requirements first.');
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

    /**
     * The refusal `documentInUse` while memberships or events still ask an agreement, in the words of the act
     * refused, or null where nothing asks it.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     * @param  string  $whileHoldingMemberships  The words a person reads while the agreement holds memberships.
     * @param  string  $whileTheWaiver  The words a person reads while the agreement is the waiver events ask.
     */
    private function refusalWhileAsked(Document $agreement, string $whileHoldingMemberships, string $whileTheWaiver): ?Refusal
    {
        if ($agreement->signing_holds_memberships_from !== null) {
            return new Refusal(RefusalCode::DocumentInUse, $whileHoldingMemberships, 'The agreement holds memberships at pending until it is signed.');
        }

        return $this->refusalAsTheWaiver($agreement, $whileTheWaiver);
    }

    /**
     * Whether an agreement is the liability waiver: the one the setting
     * {@see RegistrationSettings::WAIVER_AGREEMENT} names by its id, which events and doors ask (AGR-4).
     *
     * @param  Document  $agreement  The agreement.
     */
    private function isTheWaiver(Document $agreement): bool
    {
        return $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT) === $agreement->public_id;
    }

    /**
     * The refusal `documentInUse` while the setting that names the waiver events ask names an agreement, in the
     * words of the act refused, or null where it names another or none.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     * @param  string  $words  The words a person reads.
     */
    private function refusalAsTheWaiver(Document $agreement, string $words): ?Refusal
    {
        if ($this->isTheWaiver($agreement)) {
            return new Refusal(RefusalCode::DocumentInUse, $words, 'The setting '.RegistrationSettings::WAIVER_AGREEMENT.' names the agreement.');
        }

        return null;
    }
}
