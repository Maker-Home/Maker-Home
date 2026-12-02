<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\Document;
use App\ApiClient\DocumentInclude;
use App\ApiClient\DocumentVersionList;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IncludeStatus;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Response;

/**
 * Who the documents' screens open for (docs/design.md CNT-7, AGR-1, PRM-5): a person whose role reads
 * every document, and a person whose role manages agreements, since an agreement is a document that must be
 * signed and these screens are the one place it is written. The list and the reads answer anyone what
 * they may read, so a screen opens only through a role whose powers count now
 * ({@see AdminAnswers::unlessRoleGives()}); a person who manages agreements and reads no document as an
 * admin is read what everyone is, the agreements among it.
 *
 * One document's page, its Edit, its files and its versions open as well to a person the document itself
 * says may change it (`yours.mayChange`), such as the steward of the certifications that carry it: the read
 * is asked for a person whose role manages certifications or documents, and the page opens only where the
 * server answers that they may change it; where it does not and their role's powers do not count now, they
 * are asked for the second factor, as the server asks it of their writes. Anyone else is refused as
 * before, and nothing is read for them. The list of every document stays behind its role, so the page of
 * such a person leads back to the certification that carries the document.
 */
final readonly class DocumentScreen
{
    /** The permission of reading every document, which the documents' reads also ask and no operation asks as its own. */
    private const PermissionKey READS_EVERY = PermissionKey::MessagesDocumentView;

    /**
     * @param  AdminAnswers  $pages  The refused page.
     * @param  CurrentPerson  $person  The permissions the person's roles give.
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $organization  The organization the page's moments are drawn in, read with them.
     * @param  UrlGenerator  $urls  Where a document's page leads back to.
     */
    public function __construct(
        private AdminAnswers $pages,
        private CurrentPerson $person,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
    ) {}

    /**
     * The refused page of a documents' screen, or null where it opens.
     *
     * @param  string  $title  The screen's title.
     */
    public function unopened(string $title): ?Response
    {
        return $this->pages->unlessRoleGives(! $this->readsEvery() && $this->person->mayCall('setDocumentSigning') ? 'setDocumentSigning' : self::READS_EVERY, $title);
    }

    /**
     * One document as its screen reads it (readDocument), for a person the screen opens for
     * ({@see self::unopened()}), or for one the document says may change it; otherwise the refused page, or
     * the page of the API's refusal of the read.
     *
     * @param  string  $documentId  The document's id.
     * @param  string  $title  The screen's title.
     */
    public function opened(string $documentId, string $title): Document|Response
    {
        return $this->read($documentId, $title, $this->unopened($title));
    }

    /**
     * One document as its page reads it (readDocument), for a person the screen opens for or one the
     * document says may change it, as {@see self::opened()} answers, with a page of its versions: the first is
     * the read's include of them (`versions`, the first page of listDocumentVersions, API-25), and a later one is
     * read from the list in the same round, a refusal of that list given as it came, and an include not given as
     * the card draws it. Where the screen does not open and the person's role could not let them write it,
     * nothing is read.
     *
     * @param  string  $documentId  The document's id.
     * @param  string  $title  The screen's title.
     * @param  ?string  $cursor  The cursor of the page of the versions; null for the first.
     * @return array{Document, DocumentVersionList|Refusal|ShownRefusal}|Response
     */
    public function openedWithVersions(string $documentId, string $title, ?string $cursor): array|Response
    {
        $unopened = $this->unopened($title);
        if ($unopened !== null && ! $this->mayWrite()) {
            return $unopened;
        }
        $this->organization->ask();
        $documentAsked = $this->pool->readDocument($documentId, $cursor === null ? DocumentInclude::Versions->value : null);
        $versionsAsked = $cursor === null ? null : $this->pool->listDocumentVersions($documentId, $cursor, returnTotalSize: true);
        $this->pool->send();
        $document = $this->decided($documentAsked->answer(), $title, $unopened);
        if (! $document instanceof Document) {
            return $document;
        }

        return [$document, $versionsAsked?->answer() ?? $document->included->versions ?? (IncludeStatus::of($document->includable, $document->includeWaiting, DocumentInclude::Versions) ?? IncludeStatus::Failed)->shown()];
    }

    /**
     * One document as a form of it reads it (readDocument), for a person whose role reads every document,
     * or for one the document says may change it: the forms of who can read it and of its files, which an
     * agreement, the one document that managing agreements alone writes, never takes. Otherwise the refused
     * page, or the page of the API's refusal of the read.
     *
     * @param  string  $documentId  The document's id.
     * @param  string  $title  The form's title.
     */
    public function openedToWriters(string $documentId, string $title): Document|Response
    {
        return $this->read($documentId, $title, $this->pages->unlessRoleGives(self::READS_EVERY, $title));
    }

    /**
     * The refused page of a document's file, or null where it may be fetched: for a person whose role reads
     * every document, as before, or one the document says may change it.
     *
     * @param  string  $documentId  The document's id.
     * @param  string  $title  The page's title where it is refused.
     */
    public function unopenedFile(string $documentId, string $title): ?Response
    {
        $unopened = $this->pages->unlessRoleGives(self::READS_EVERY, $title);
        if ($unopened === null) {
            return null;
        }
        $read = $this->read($documentId, $title, $unopened);

        return $read instanceof Document ? null : $read;
    }

    /**
     * Whether the person's roles give what deleting a document and putting it in the menu or taking it off
     * ask, beside its `yours.mayChange`: managing agreements for one that must be signed, which is written
     * with that alone, and managing documents for any other. An area's steward writes the documents of
     * their certifications and holds neither.
     *
     * @param  Document  $document  The document, as it was read.
     */
    public function managesIt(Document $document): bool
    {
        return $this->person->mayCall($document->signing !== null ? 'setDocumentSigning' : 'changeDocument');
    }

    /**
     * Which of the fields of the document's page are open to the person (ShowDocument, ChangeDocument), each false on a deleted document, which the server
     * changes no more: `publish`, the title and the text, or the title and the web address, never an
     * agreement's (`yours.mayPublish`); `audience`, who can read it, never an agreement's
     * (`yours.mayChange`); `menu`, the menu's tick (`yours.mayChange` and roles that manage the document);
     * `set`, signing's terms and putting the tick on (setDocumentSigning); `clear`, taking the tick off an
     * agreement (clearDocumentSigning). A link is never signed.
     *
     * @param  Document  $document  The document, as it was read.
     * @return array{publish: bool, audience: bool, menu: bool, set: bool, clear: bool}
     */
    public function fieldsOpen(Document $document): array
    {
        $open = $document->retiredAt === null;
        $agreement = $document->signing !== null;
        $signable = $open && $document->linkAddress === null;

        return [
            'publish' => $open && ! $agreement && $document->yours->mayPublish,
            'audience' => $open && ! $agreement && $document->yours->mayChange,
            'menu' => $open && $document->yours->mayChange && $this->managesIt($document),
            'set' => $signable && $this->person->mayCall('setDocumentSigning'),
            'clear' => $signable && $agreement && $this->person->mayCall('clearDocumentSigning'),
        ];
    }

    /**
     * Which of the fields of the document's page apply to it as it stands and are closed to the person for want
     * of permission alone, as the document's answer says (`yours`) or as the person is known not to be allowed
     * the call ({@see CurrentPerson::knownNotPermitted()}): each is drawn disabled, and a change of it posted
     * anyway is answered as its disabled control would be ({@see ChangeDocument}). A field the document's state
     * rules out (deleted, an agreement's text, a link's signing) is false here: it is not drawn, and not read.
     *
     * @param  Document  $document  The document, as it was read.
     * @return array{publish: bool, audience: bool, menu: bool, set: bool, clear: bool}
     */
    public function closedByPermission(Document $document): array
    {
        $open = $document->retiredAt === null;
        $agreement = $document->signing !== null;
        $signable = $open && $document->linkAddress === null;

        return [
            'publish' => $open && ! $agreement && ! $document->yours->mayPublish,
            'audience' => $open && ! $agreement && ! $document->yours->mayChange,
            'menu' => $open && (! $document->yours->mayChange || $this->person->knownNotPermitted($agreement ? 'setDocumentSigning' : 'changeDocument')),
            'set' => $signable && $this->person->knownNotPermitted('setDocumentSigning'),
            'clear' => $signable && $agreement && $this->person->knownNotPermitted('clearDocumentSigning'),
        ];
    }

    /**
     * Where the document's page leads back to, with its words: the list of every document for a person the
     * documents' screens open for; for anyone else, who opened it because the document says they may
     * change it, the page of the first certification its read names among those that carry it; the list
     * where it names none.
     *
     * @param  Document  $document  The document, as it was read.
     * @return array{href: string, label: string}
     */
    public function backTo(Document $document): array
    {
        $certification = $document->certifications[0] ?? null;
        if ($certification === null || $this->readsEvery() || $this->person->mayCall('setDocumentSigning')) {
            return ['href' => $this->urls->route('admin.documents.index'), 'label' => 'Documents'];
        }

        return ['href' => $this->urls->route('admin.certifications.show', ['certificationId' => $certification->id]), 'label' => $certification->name];
    }

    /**
     * The document, where the role opens the screen or the read says the person may change it.
     *
     * @param  string  $documentId  The document's id.
     * @param  string  $title  The screen's title.
     * @param  ?Response  $unopened  The role's refused page; null where the role opens the screen.
     */
    private function read(string $documentId, string $title, ?Response $unopened): Document|Response
    {
        if ($unopened !== null && ! $this->mayWrite()) {
            return $unopened;
        }

        return $this->decided($this->pool->readDocument($documentId)->answer(), $title, $unopened);
    }

    /**
     * The document read, where the role opens the screen or the read says the person may change it;
     * otherwise the refused page, or the page of the API's refusal of the read.
     *
     * @param  Document|Refusal  $document  The document's read, as it was answered.
     * @param  string  $title  The screen's title.
     * @param  ?Response  $unopened  The role's refused page; null where the role opens the screen.
     */
    private function decided(Document|Refusal $document, string $title, ?Response $unopened): Document|Response
    {
        if ($unopened !== null) {
            if ($document instanceof Document && $document->yours->mayChange) {
                return $document;
            }

            // A role whose powers do not count now writes nothing: the person is asked for the second factor, as the server asks it of their writes.
            return $this->pages->unlessRoleGives($this->writingPermission(), $title) ?? $unopened;
        }

        return $document instanceof Refusal ? $this->pages->refusedPage($document, 'readDocument', $title) : $document;
    }

    /**
     * Whether the person's role could let them write a document they do not read as an admin: one that
     * manages certifications, whose steward writes the documents those carry, or one that manages documents.
     * Whether they may write this one is the read's to answer.
     */
    private function mayWrite(): bool
    {
        return $this->person->mayCall('changeCertification') || $this->person->mayCall('changeDocument');
    }

    /**
     * The operation by which the person could write a document they do not read as an admin, of those
     * {@see self::mayWrite()} asks, by its id.
     */
    private function writingPermission(): string
    {
        return $this->person->mayCall('changeDocument') ? 'changeDocument' : 'changeCertification';
    }

    /**
     * Whether the person's roles read every document: the permission the contract says the documents'
     * reads also ask (`x-alsoAsks`), which no operation asks as its own, so it is read from the
     * permissions held.
     */
    private function readsEvery(): bool
    {
        return in_array(self::READS_EVERY->value, $this->person->permissions(), true);
    }
}
