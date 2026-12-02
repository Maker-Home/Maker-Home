<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Contracts\HookAnnouncer;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile;
use App\Models\Files\StoredFile;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Audit\AuditReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RecordPermissions;
use App\Services\RateLimits\AfterTransactions;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Documents\DocumentChange;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\DocumentWriting;
use App\Support\Documents\VersionPdfRefused;
use App\Support\Files\FileRefused;
use App\Support\Memberships\MembershipFacts;
use App\Support\Notifications\RecordNames;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The documents and their versions (docs/design.md CNT-1, CNT-2, CNT-4, CNT-6, CNT-7): the one place a document
 * is made, published, changed, retired, found and listed, and the one place it is asked who may read one
 * ({@see refusalToRead()}). Who may change one is the permission function's; each change is audited. The documents there were before are entered by hand through the same operations, since
 * the system they come from gives no way to read them (CNT-6).
 *
 * A document is made with its first version, so every document has one: the newest is the document as it stands. A
 * new title or body is published as a new version holding them and the document's files as they stand, with
 * who made it, and a text that is the current one again writes nothing ({@see DocumentVersions}). A version of an
 * agreement may be given as a PDF instead ({@see publishPdf()}): an empty body and one PDF file kept with the
 * version, written together or not at all ({@see DocumentVersionPdfs}). A version is
 * written under a lock on its document, the one its files and its retirement take, so two at once are numbered
 * one after the other and neither is lost; one that names the version it was made from is refused once the
 * document has moved past it, so an admin who edited a document that changed meanwhile is told, and
 * overwrites nothing. Who may read a document and whether it is listed in the menu are properties of the
 * document, changed under the same lock and in no version. An audience names a set of people from the registry
 * of sets ({@see PeopleSets}), with the plan or role the set names, which the set must say can be chosen when it
 * is chosen; a document with no set is for everyone.
 *
 * Whether a document must be signed is a property of the document too, with the terms of its signatures, set
 * and cleared under the same lock and in no version (CNT-7, AGR-1). A document that must be signed is an
 * agreement: it is for everyone, and holds no file, so signing is refused on one for fewer or with files, and
 * while it is on its audience is not changed and it takes no file. Who writes it is the permission function's
 * ({@see mayChange()}). A version of it may name the day by which everyone signs it again, kept on the version.
 *
 * A document that goes with certifications, need not be signed and is not in the menu is written by those
 * certifications' stewards as well, as the permission function answers it ({@see AttachedDocuments}); they
 * read it as they write it, whoever it is for, and neither retire it nor put it in the menu, which is the
 * admins' who manage documents.
 *
 * Retiring a document removes its files and keeps the document and every version of it: it is shown to nobody
 * then but the admins who read every document, and is changed no more. Where it held files, taking them off is a
 * version of its own. A document retired already is answered as it is.
 */
final readonly class DocumentBook
{
    /** How many documents for a set are asked of who reads them at once, before a page of a list kept to the caller is cut. */
    private const int ASK_BATCH = 500;

    /** Changing a document, by its key for every record and its mine twin. */
    public const array CHANGE = [Permission::MessagesDocumentEdit, Permission::MessagesDocumentMineEdit];

    /** Publishing a version of a document, by its key for every record and its mine twin. */
    public const array PUBLISH = [Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentVersionMineCreate];

    /** Retiring a document, by its key for every record and its mine twin. */
    public const array RETIRE = [Permission::MessagesDocumentDelete, Permission::MessagesDocumentMineDelete];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Documents the lists.
     * @param  PeopleSets  $sets  The sets an audience may name.
     * @param  DocumentFiles  $files  Removes a retired document's files, and lists a document's files for a version.
     * @param  DocumentVersions  $versions  Writes and reads the versions, and reads who may read a document.
     * @param  ClockInterface  $clock  The time a document is retired.
     * @param  PermissionAnswer  $permissions  Whether a caller reads every document, or reaches one for a set.
     * @param  RecordNames  $names  The names of the plans and roles a refusal names.
     * @param  DocumentSigningColumns  $signing  Whether a document keeps whether it must be signed yet.
     * @param  MembershipDays  $days  Today, in the organization's days, from which a document holds memberships.
     * @param  DocumentLocks  $locks  The lock every change to a document takes, which asks the caller again.
     * @param  HookAnnouncer  $hooks  Announces a version of an agreement published.
     * @param  AgreementDocuments  $agreements  Whether an agreement is signed, or asked, still.
     * @param  RefusedPermissions  $refused  Counts a caller refused a document's versions, and a steward refused what only an admin who manages documents does.
     * @param  AfterTransactions  $after  Counts a refusal of the versions once the operation's transaction has ended, so the count stands.
     * @param  AuditReader  $trail  Whether a document was ever for a set of people.
     * @param  AttachedDocuments  $attached  The courses and certifications that carry a document, and whose stewards write it.
     * @param  ReadableDocuments  $readable  Which documents a caller reads by their audience.
     * @param  DocumentVersionPdfs  $pdfs  Keeps and reads the PDF of a version given as one.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private PeopleSets $sets,
        private DocumentFiles $files,
        private DocumentVersions $versions,
        private ClockInterface $clock,
        private PermissionAnswer $permissions,
        private RecordNames $names,
        private DocumentSigningColumns $signing,
        private MembershipDays $days,
        private DocumentLocks $locks,
        private HookAnnouncer $hooks,
        private AgreementDocuments $agreements,
        private RefusedPermissions $refused,
        private AfterTransactions $after,
        private AuditReader $trail,
        private AttachedDocuments $attached,
        private ReadableDocuments $readable,
        private DocumentVersionPdfs $pdfs,
    ) {}

    /**
     * Make a document with its first version: a text, or a link where the writing names a web address, which the
     * document then is in every version.
     *
     * @param  DocumentWriting  $writing  What it says.
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     * @param  bool  $inMenu  Whether it is listed on the portal's Documents list; every document is while the
     *                        migration that keeps it is pending.
     * @param  ActedBy  $by  Who makes it: a person, an integration key, or the system.
     * @return Document|Refusal A refusal with code `unknownReference` naming `audience` for a set nobody
     *                          answers, or a plan or role that is not on record.
     */
    public function create(DocumentWriting $writing, ?PeopleSetChoice $audience, bool $inMenu, ActedBy $by): Document|Refusal
    {
        $refused = $this->refusalOfAudience($audience);
        if ($refused !== null) {
            return $refused;
        }

        return $this->connections->connection()->transaction(function () use ($writing, $audience, $inMenu, $by): Document {
            $document = new Document(['retired_at' => null]);
            if ($this->versions->keptOnDocument()) {
                $document->fill(['audience_set' => $audience?->key->value, 'audience_record' => $audience?->recordId, 'in_menu' => $inMenu]);
            }
            if ($this->signing->isThere()) {
                $document->fill(['signing' => false]);
            }
            $document->save();
            $this->versions->write($document, $writing, 1, $by, [], $audience, null, self::formatOf($writing));

            return $document;
        });
    }

    /**
     * Publish a new text of a document: the next version, holding the title and the body given and the
     * document's files as they stand, under the person who wrote it; or, for a link, the title and the web address
     * given. A text that is the current one again writes nothing; a document that stands at a version given as a
     * PDF never stands at a text, so any text after it is a new version. A link stays a link: it takes a title and
     * an address and nothing else, and no other document takes an address. A version of a document that must be signed is announced as
     * `agreement.versionPublished` once it commits, with its day to sign again by (AGR-1, AGR-3). It is written
     * under the lock on the document that shuts out every signer, so no signature of the version that was current
     * is recorded after it took effect.
     *
     * @param  Document  $document  The document.
     * @param  DocumentWriting  $writing  The whole text.
     * @param  ActedBy  $by  Who publishes it: a person, an integration key, or the system.
     * @param  ?string  $signAgainBy  The day by which everyone who signed an earlier version signs this one,
     *                                `Y-m-d`, checked by the caller as after today and kept on the version; null
     *                                for none. Only a document that must be signed takes one.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return DocumentVersion|Refusal The version the document stands at after it; the permission function's
     *                                 refusal where the caller may not write the document as it now stands; a
     *                                 refusal with code `documentRetired` for a retired document, or `malformed`
     *                                 naming `signAgainBy` for a day on a document that need not be signed,
     *                                 `body` for a text on a link, or `linkAddress` for an address on any other
     *                                 document.
     */
    public function publish(Document $document, DocumentWriting $writing, ActedBy $by, ?string $signAgainBy, ?Caller $caller): DocumentVersion|Refusal
    {
        return $this->published($document, $signAgainBy, $caller, $writing->linkAddress === null ? 'body' : 'linkAddress', function (Document $locked, DocumentVersion $current) use ($writing, $by, $signAgainBy): DocumentVersion {
            if ($current->body_format !== DocumentBodyFormat::Pdf && $writing->sameAs(DocumentVersions::writingOf($current))) {
                return $current;
            }

            return $this->versions->write($locked, $writing, $current->number + 1, $by, $this->files->of($locked), $this->versions->audienceOf($locked, $current), $signAgainBy, self::formatOf($writing));
        });
    }

    /**
     * Publish a version of an agreement given as a PDF (AGR-1): the next version, of format `pdf`, with the title
     * given, an empty body and no document files, and the PDF kept with it by the files part, in one transaction
     * under the document's lock, as {@see publish()} writes a text, with the same check of who may write it, the
     * same day to sign again by and the same announcement. Only a document that must be signed takes one. The same
     * PDF, to the byte by its SHA-256, under the same title as the version it stands at writes nothing. A PDF the
     * files part refuses undoes the version, its audit entries and its announcement whole, so no version of format
     * `pdf` ever stands without its file, and nothing is left of the publish.
     *
     * @param  Document  $document  The document.
     * @param  string  $title  The version's title.
     * @param  \SplFileObject  $pdf  The PDF's bytes; read from its start, and rewound.
     * @param  ActedBy  $by  Who publishes it: a person, an integration key, or the system.
     * @param  ?string  $signAgainBy  The day by which everyone who signed an earlier version signs this one, as
     *                                {@see publish()} takes it; null for none.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return DocumentVersion|Refusal The version the document stands at after it; as {@see publish()} refuses; a
     *                                 refusal with code `documentNotAgreement` for a document that need not be
     *                                 signed, `fileRefused` naming `pdfBase64` for bytes that are not a PDF or are
     *                                 more than {@see DocumentVersionPdfs::MAX_BYTES}, or `unavailable` when no
     *                                 storage plugin can take it now.
     */
    public function publishPdf(Document $document, string $title, #[\SensitiveParameter] \SplFileObject $pdf, ActedBy $by, ?string $signAgainBy, ?Caller $caller): DocumentVersion|Refusal
    {
        try {
            return $this->published($document, $signAgainBy, $caller, 'pdfBase64', function (Document $locked, DocumentVersion $current) use ($title, $pdf, $by, $signAgainBy): DocumentVersion {
                $sha256 = self::sha256Of($pdf);
                if ($current->body_format === DocumentBodyFormat::Pdf && $current->title === $title && ($this->pdfs->of([$current])[$current->id] ?? null)?->sha256 === $sha256) {
                    return $current;
                }
                $version = $this->versions->write($locked, new DocumentWriting($title, ''), $current->number + 1, $by, [], $this->versions->audienceOf($locked, $current), $signAgainBy, DocumentBodyFormat::Pdf);
                $kept = $this->pdfs->keep($version, $pdf);
                if (! $kept instanceof StoredFile) {
                    // Undone whole: the version, its audit entries and its announcement with it.
                    throw new VersionPdfRefused($kept);
                }

                return $version;
            });
        } catch (VersionPdfRefused $refused) {
            return $refused->refusal instanceof FileRefused
                ? new Refusal(RefusalCode::FileRefused, 'An agreement\'s PDF must be a PDF file of up to 5 MB.', "The file was refused: {$refused->refusal->reason->value}. Its type is decided from its bytes.", ['pdfBase64' => 'This is not a PDF file of up to 5 MB.'])
                : $refused->refusal;
        }
    }

    /**
     * The one path a version is published by, as text, as a PDF or as a link: in one transaction, the document
     * locked to write with the permission to manage documents, which on a document that must be signed asks
     * whoever manages agreements; a retired document refused; a text or a PDF refused on a link, and an address on
     * any other document, so a link stays a link; a PDF refused on a document that need not be signed; a day to
     * sign again by refused on one; then the version written, and, where it is new and the document must be
     * signed, announced.
     *
     * @param  Document  $document  The document.
     * @param  ?string  $signAgainBy  The day to sign again by; null for none.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @param  'body'|'pdfBase64'|'linkAddress'  $given  The field the version is given by: a text, a PDF, which
     *                                                   only a document that must be signed takes, or a link's
     *                                                   address, which only a link takes.
     * @param  Closure(Document, DocumentVersion): DocumentVersion  $write  Writes the version, given the document
     *                                                                      locked and the version it stands at,
     *                                                                      and answers it; the one it stands at
     *                                                                      where nothing is written.
     * @return DocumentVersion|Refusal As {@see publish()} and {@see publishPdf()} answer.
     */
    private function published(Document $document, ?string $signAgainBy, ?Caller $caller, string $given, Closure $write): DocumentVersion|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($document, $signAgainBy, $caller, $given, $write): DocumentVersion|Refusal {
            $locked = $this->locks->lockToWrite($document, $caller, [Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentVersionMineCreate]);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at !== null) {
                return DocumentFiles::retired();
            }
            $current = $this->versions->current($locked);
            if (($current->body_format === DocumentBodyFormat::Link) !== ($given === 'linkAddress')) {
                return $given === 'linkAddress'
                    ? StandardRefusals::malformed(['linkAddress' => 'Only a link takes a web address.'], 'linkAddress is taken only on a document that is a link.')
                    : StandardRefusals::malformed([$given => 'A link takes a web address, not text or a file.'], 'The document is a link: a version of it takes title and linkAddress.');
            }
            if ($given === 'pdfBase64' && ! $locked->mustBeSigned()) {
                return new Refusal(RefusalCode::DocumentNotAgreement, 'Only an agreement can be a PDF. Require signing first.', 'A version given as a PDF is taken only on a document that must be signed.');
            }
            if ($signAgainBy !== null && ! $locked->mustBeSigned()) {
                return StandardRefusals::malformed(['signAgainBy' => 'Only an agreement asks people to sign again.'], 'signAgainBy is taken only on a document that must be signed.');
            }
            $version = $write($locked, $current);
            if ($version->id !== $current->id && $locked->mustBeSigned()) {
                $this->hooks->announce(HookName::AgreementVersionPublished, ['documentId' => $locked->public_id, 'versionNumber' => $version->number, 'signAgainBy' => $signAgainBy]);
            }

            return $version;
        });
    }

    /**
     * How a version written is drawn: a link where its writing names an address, and as Markdown otherwise.
     *
     * @param  DocumentWriting  $writing  What it says.
     */
    private static function formatOf(DocumentWriting $writing): DocumentBodyFormat
    {
        return $writing->linkAddress === null ? DocumentBodyFormat::Markdown : DocumentBodyFormat::Link;
    }

    /**
     * The SHA-256 of a file's bytes, in lower-case hexadecimal, read from its start; the file is rewound.
     *
     * @param  \SplFileObject  $file  The file.
     */
    private static function sha256Of(#[\SensitiveParameter] \SplFileObject $file): string
    {
        $file->rewind();
        $digest = hash_init('sha256');
        while (! $file->eof()) {
            $chunk = $file->fread(1 << 20);
            if ($chunk === false) {
                throw new \RuntimeException('The file could not be read.');
            }
            hash_update($digest, $chunk);
        }
        $file->rewind();

        return hash_final($digest);
    }

    /**
     * Change a document's properties, who may read it and whether it is listed, each sent and nothing else,
     * through the document's own audit path. No version is written.
     *
     * @param  Document  $document  The document; it is given the stored values after the change.
     * @param  DocumentChange  $change  What changes.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return Document|Refusal The document; the permission function's refusal where the caller may not write the
     *                          document as it now stands, and `permissionMissing` naming the permission to manage
     *                          documents for a steward who puts it in the menu or takes it out; a refusal with code
     *                          `documentRetired` for a retired document,
     *                          `documentSigned` for a change of who may read a document that must be signed,
     *                          which everyone reads, or `unknownReference` naming `audience` as
     *                          {@see create()} refuses it.
     *
     * @throws \LogicException While the migration that keeps the properties on the document is pending, which
     *                         the operation refuses before it comes here.
     */
    public function change(Document $document, DocumentChange $change, ?Caller $caller): Document|Refusal
    {
        if (! $this->versions->keptOnDocument()) {
            throw new \LogicException('A document\'s properties are changed once they are kept on the document.');
        }
        $refused = $change->setsAudience ? $this->refusalOfAudience($change->audience) : null;
        if ($refused !== null) {
            return $refused;
        }

        return $this->connections->connection()->transaction(function () use ($document, $change, $caller): Document|Refusal {
            $locked = $this->locks->lockToWrite($document, $caller, [Permission::MessagesDocumentEdit, Permission::MessagesDocumentMineEdit]);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at !== null) {
                return DocumentFiles::retired();
            }
            if ($change->inMenu !== null && $caller !== null && ! $locked->mustBeSigned() && ! $this->changesAny($caller, Permission::MessagesDocumentEdit)) {
                return $this->refusedToSteward($caller);
            }
            if ($change->setsAudience && $locked->mustBeSigned()) {
                return DocumentFiles::signed('You can\'t change who can read an agreement. Everyone reads it.', 'The document must be signed, so it is for everyone and its audience is not changed.');
            }
            if ($change->setsAudience) {
                $locked->audience_set = $change->audience?->key->value;
                $locked->audience_record = $change->audience?->recordId;
            }
            if ($change->inMenu !== null) {
                $locked->in_menu = $change->inMenu;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            return $document;
        });
    }

    /**
     * Retire a document: its files are removed, as a version of their own where it held any, and it is shown
     * to nobody but the admins who manage documents. A document retired already is left as it is. An agreement
     * is retired only once nothing asks it: it holds no membership, and no certification not deleted and no area
     * not retired requires it; retired, it asks nobody to sign, and every version and signature of it is kept. A document a course or a
     * certification carries is not retired, and a steward who writes it retires none.
     *
     * @param  Document  $document  The document; it is given the stored values after the change.
     * @param  ActedBy  $by  Who retires it: a person, an integration key, or the system.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return Document|Refusal The document; the permission function's refusal where the caller may not write
     *                          the document as it now stands, and `permissionMissing` naming the permission to
     *                          manage documents for a steward who writes it; a refusal with code `documentInUse` for
     *                          an agreement that holds memberships or that a certification or an area requires,
     *                          and for a document a course or a certification carries.
     */
    public function retire(Document $document, ActedBy $by, ?Caller $caller): Document|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($document, $by, $caller): Document|Refusal {
            $locked = $this->locks->lockToWrite($document, $caller, [Permission::MessagesDocumentDelete, Permission::MessagesDocumentMineDelete]);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at === null) {
                if ($caller !== null && ! $locked->mustBeSigned() && ! $this->changesAny($caller, Permission::MessagesDocumentDelete)) {
                    return $this->refusedToSteward($caller);
                }
                $inUse = ($locked->mustBeSigned() ? $this->agreements->refusalToRetire($locked) : null) ?? $this->attached->refusalToRetire($locked);
                if ($inUse !== null) {
                    return $inUse;
                }
                if ($this->files->removeAllOf($locked) > 0) {
                    $this->versions->next($locked, $by, []);
                }
                $locked->retired_at = CarbonImmutable::instance($this->clock->now());
                $locked->save();
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            return $document;
        });
    }

    /**
     * Make a document one that must be signed, an agreement, or set the terms of one that must be already, under
     * the document's lock, through its own audit path (CNT-7, AGR-1). Holding memberships follows an agreement's
     * rule: turned on, it holds a membership whose cover begins from tomorrow in the organization's days; turned
     * on while it holds them, it keeps its day; turned off, the day is cleared. Terms that are the stored ones
     * again write nothing. Signing is turned on only over the text the caller read: the operation takes the
     * document's version tag in If-Match, compared under the lock before this is reached (API-26), so a version
     * published meanwhile by someone who does not manage agreements is never the one people sign.
     *
     * @param  Document  $document  The document; it is given the stored values after the change.
     * @param  bool  $holdsMemberships  Whether it holds a membership at pending until it is signed.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for signatures that never run out.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return Document|Refusal The document; the permission function's refusal where the caller may not set it
     *                          now; a refusal with code `documentRetired` for a retired document,
     *                          `documentNotSignable` for a document for fewer than everyone or one that holds
     *                          files, now or at any version before, `documentIsLink` for a link, or
     *                          `unavailable` while the migration that keeps signing is pending.
     */
    public function setSigning(Document $document, bool $holdsMemberships, ?int $signatureLifetimeDays, ?Caller $caller): Document|Refusal
    {
        if (! $this->signing->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t require signing until the update finishes.', 'The migration that keeps whether a document must be signed has not run.');
        }

        return $this->connections->connection()->transaction(function () use ($document, $holdsMemberships, $signatureLifetimeDays, $caller): Document|Refusal {
            $locked = $this->locks->lockToWrite($document, $caller, Permission::MessagesDocumentSigningEdit);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at !== null) {
                return DocumentFiles::retired();
            }
            if ($this->versions->audienceOf($locked, $this->versions->current($locked)) !== null) {
                return self::notSignable('Only a document that everyone can read can be signed. Change who can read it to everyone first.', 'The document is for a set of people; a document that must be signed is for everyone.');
            }
            if ($this->versions->current($locked)->body_format === DocumentBodyFormat::Link) {
                return new Refusal(RefusalCode::DocumentIsLink, 'A link can\'t be signed.', 'The document is a link, which is never signed.');
            }
            if ($this->files->of($locked) !== []) {
                return self::notSignable('A document with files can\'t be signed. Remove its files first.', 'The document holds files; a document that must be signed holds none.');
            }
            if (! $locked->mustBeSigned() && $this->hadFewerReadersOrFiles($locked)) {
                return self::notSignable('This document was once for fewer people or held files, and every version of an agreement can be read by anyone. Make a new document for the agreement.', 'A version of the document was written while it was for a set of people, or held files; every version of a document that must be signed is public.');
            }
            $locked->signing = true;
            if (! $holdsMemberships) {
                $locked->signing_holds_memberships_from = null;
            } elseif ($locked->signing_holds_memberships_from === null) {
                $locked->signing_holds_memberships_from = MembershipFacts::addDays($this->days->today(), 1);
            }
            $locked->signing_lifetime_days = $signatureLifetimeDays;
            if ($locked->isDirty()) {
                $locked->save();
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            return $document;
        });
    }

    /**
     * Make a document one that need not be signed, clearing its terms, under the document's lock, through its own
     * audit path. Its signatures stay, each naming the version that was signed. While it stands at a version
     * given as a PDF, which only an agreement takes, it stays one that must be signed; and while a certification not deleted or an area not
     * retired requires it, it stays one too. A document that need not be signed, as every document is while the migration that keeps
     * signing is pending, is left as it stands.
     *
     * @param  Document  $document  The document; it is given the stored values after the change.
     * @param  ?Caller  $caller  Who is calling, asked again under the lock; null for the system's own act.
     * @return Document|Refusal The document; the permission function's refusal where the caller may not clear it
     *                          now; a refusal with code `documentRetired` for a retired document,
     *                          `documentIsPdf` for one that stands at a version given as a PDF, or `documentInUse` for one that a
     *                          certification or an area requires.
     */
    public function clearSigning(Document $document, ?Caller $caller): Document|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($document, $caller): Document|Refusal {
            $locked = $this->locks->lockToWrite($document, $caller, Permission::MessagesDocumentSigningDelete);
            if ($locked instanceof Refusal) {
                return $locked;
            }
            if ($locked->retired_at !== null) {
                return DocumentFiles::retired();
            }
            // A document that need not be signed takes files, and a file writes the next version as text, so a PDF
            // left current would silently become an empty text.
            if ($locked->mustBeSigned() && $this->versions->current($locked)->body_format === DocumentBodyFormat::Pdf) {
                return new Refusal(RefusalCode::DocumentIsPdf, 'Publish the agreement as text first, then stop requiring signing.', 'The document stands at a version given as a PDF, which only an agreement takes.');
            }
            $inUse = $locked->mustBeSigned() ? $this->agreements->refusalToClearSigning($locked) : null;
            if ($inUse !== null) {
                return $inUse;
            }
            if ($locked->mustBeSigned()) {
                $locked->fill(['signing' => false, 'signing_holds_memberships_from' => null, 'signing_lifetime_days' => null]);
                $locked->save();
            }
            $document->setRawAttributes($locked->getAttributes(), true);

            return $document;
        });
    }

    /**
     * Whether the caller may change a document as it stands: the permission function's answer for it, to manage
     * documents, which for a document that must be signed is whoever manages agreements, and for one that goes
     * with certifications its stewards as well; false for a retired document, which is changed no more.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     * @param  Permission  ...$permissions  The acts asked, any one of which answers ({@see CHANGE}, {@see PUBLISH}, {@see RETIRE}): all three where none is named.
     */
    public function mayChange(Caller $caller, Document $document, Permission ...$permissions): bool
    {
        return $document->retired_at === null && $this->permissions->forRecord($caller, $permissions === [] ? [...self::CHANGE, ...self::PUBLISH, ...self::RETIRE] : array_values($permissions), $this->attached->readLater($document)) === true;
    }

    /**
     * Of some documents, those the caller may read ({@see refusalToRead()}, without a steward's own reading), asked
     * once for each audience among them: every one to a caller who reads every document, a retired one to nobody
     * else.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The documents.
     * @param  array<int, DocumentVersion>  $current  The version each stands at, by its row key.
     * @return list<Document> Those the caller may read, in the order given.
     */
    public function readableAmong(Caller $caller, array $documents, array $current): array
    {
        return $this->readable->among($caller, $documents, $current);
    }

    /**
     * A document by its public id, retired or not; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Document
    {
        return Document::query()->where('public_id', $publicId)->first();
    }

    /**
     * A document as a path names it: the document for a set of people while it is shown to one, and otherwise its
     * plain record (a document for everyone, or a retired document), which no relationship reaches. A document not
     * retired reads the certifications whose stewards write it when the permission function first asks.
     *
     * @param  Document  $document  The document.
     */
    public function inPath(Document $document): Document|DocumentForAudience
    {
        if ($document->retired_at !== null) {
            return $document;
        }
        $this->attached->readLater($document);
        $current = $this->versions->current($document);
        $audience = $this->versions->audienceOf($document, $current);

        return $audience === null ? $document : new DocumentForAudience($document, $current, $audience);
    }

    /**
     * The version a document stands at: its newest.
     *
     * @param  Document  $document  The document.
     *
     * @throws \LogicException When it has none, which a document made here never lacks.
     */
    public function current(Document $document): DocumentVersion
    {
        return $this->versions->current($document);
    }

    /**
     * The version each of some documents stands at ({@see DocumentVersions::currentOf()}).
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, DocumentVersion> By the documents' row keys.
     *
     * @throws \LogicException When a document has no version, which a document made here never lacks.
     */
    public function currentOf(array $documents): array
    {
        return $this->versions->currentOf($documents);
    }

    /**
     * One version of a document by its number, or null.
     *
     * @param  Document  $document  The document.
     * @param  int  $number  The number.
     */
    public function findVersion(Document $document, int $number): ?DocumentVersion
    {
        return DocumentVersion::query()->where('document_id', $document->id)->where('number', $number)->first();
    }

    /**
     * One page of a document's versions, the first first.
     *
     * @param  Document  $document  The document.
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<DocumentVersion>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function versions(Document $document, PageRequest $request): ListPage|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = DocumentVersion::query()->where('document_id', $document->id)->orderBy('number');

        /** @var ListPage<DocumentVersion>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * Why the caller may not read a document's versions, or null where they may (CNT-4, AGR-1): every version
     * of a document that must be signed is read by anyone, with no credential or any, since it is what people
     * sign; the versions of any other document are read by a caller who reads every document
     * ({@see readsEvery()}), and by a steward who writes it ({@see mayChange()}). Anyone else is given the one
     * refusal at the records naming the permission to read every document ({@see RecordPermissions::notPermitted()}),
     * counted here against a caller who is someone once the operation's transaction has ended, since the reads
     * are public and the step that counts a refusal at the records counts none for a public operation.
     *
     * @param  Request  $request  The call, which names the caller.
     * @param  Document  $document  The document.
     */
    public function refusalToReadVersions(Request $request, Document $document): ?Refusal
    {
        $caller = Caller::of($request);
        if ($this->readsVersions($caller, $document)) {
            return null;
        }
        if ($caller->logName() !== 'nobody') {
            $this->after->run(function () use ($caller): void {
                $this->refused->refusedPermission($caller->logName());
            });
        }

        return RecordPermissions::notPermitted($request, Permission::MessagesDocumentView);
    }

    /**
     * Whether the caller reads a document's versions (CNT-4, AGR-1): anyone reads those of a document that must be
     * signed; those of any other, a caller who reads every document or a steward who writes it. The one rule the list
     * of versions refuses by ({@see refusalToReadVersions()}) and its include answers by.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     */
    public function readsVersions(Caller $caller, Document $document): bool
    {
        return $document->mustBeSigned() || $this->readsEvery($caller) || $this->mayChange($caller, $document);
    }

    /**
     * Whether the caller reads every document, retired ones and those for any set included: they hold the
     * permission to read every document, or to manage documents, for every record, live now. A caller who may
     * write a document reads it, since every write answers the document whole, and a role or a key that holds
     * the permission to edit every document is answered as one that reads every one.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEvery(Caller $caller): bool
    {
        return $this->readable->readsEvery($caller);
    }

    /**
     * Whether the caller may change documents: they hold the permission to manage them for every record, by a
     * role live now or a key's grant. A caller who manages agreements alone is not one: they write the documents
     * that must be signed, which {@see mayChange()} answers one by one.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  The acts asked, any one of which answers: editing and deleting where none is named.
     */
    public function changesAny(Caller $caller, Permission ...$permissions): bool
    {
        foreach ($permissions === [] ? [Permission::MessagesDocumentEdit, Permission::MessagesDocumentDelete] : $permissions as $permission) {
            if ($this->permissions->holdsForEveryRecord($caller, $permission) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the caller may not read a document, asked in one order, the one place it is asked (docs/design.md
     * CNT-1, CNT-2, CNT-3, API-18): null where they may.
     *
     * 1. A retired document is read by a caller who reads every document, and anyone else is refused
     *    `permissionMissing` naming the permission to read every document;
     *    the operation that returns it marks it as its own ({@see RecordPermissions::notPermitted()}).
     * 2. A document for everyone is read by every caller, with no credential, a personal token, a link's
     *    token or any key.
     * 3. A document for a set of people is read by a caller who reads every document. A link's token, issued
     *    for one record, is refused `scopeExcludes`. A caller whom the permission function reaches by the
     *    permission to read documents, which it gives to the people in the set, reads it: a personal token
     *    reads it as its person does (API-18). Anyone else, a caller with no credential included, is refused
     *    `audienceExcludes`, naming the set: a document is no person's record and its being there is no
     *    secret, so the refusal is not counted as a permission refused. A steward who writes it
     *    ({@see mayChange()}) reads it, whoever it is for, since nobody writes what they may not read.
     *
     * A file obeys its document, so it is asked of the file's document.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     * @param  ?DocumentVersion  $current  The version it stands at, where the caller has it.
     */
    public function refusalToRead(Caller $caller, Document $document, ?DocumentVersion $current = null): ?Refusal
    {
        if ($document->retired_at !== null) {
            return $this->readsEvery($caller) ? null : StandardRefusals::recordRefused(Permission::MessagesDocumentView);
        }
        $current ??= $this->versions->current($document);
        $audience = $this->versions->audienceOf($document, $current);
        if ($audience === null || $this->readsEvery($caller)) {
            return null;
        }
        if (! TokenChoice::admits($caller, Permission::MessagesDocumentMineView, false)) {
            return StandardRefusals::scopeExcludes();
        }
        $answer = $this->permissions->forRecord($caller, Permission::MessagesDocumentMineView, new DocumentForAudience($document, $current, $audience));
        // Nobody writes what they may not read: a steward who writes it reads it, whoever it is for (CNT-2, CNT-7).
        if ($answer === true || $this->mayChange($caller, $document)) {
            return null;
        }

        return $answer->code === RefusalCode::AudienceExcludes ? $answer : $this->outside($audience);
    }

    /**
     * One page of the documents the caller may read, as {@see readableQuery()} keeps them, by the title of the
     * version each stands at, then by when it was made; the cursor carries both.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  ?bool  $inMenu  True for only the documents listed in the menu, false for only those that are
     *                         not, a retired one among them; null for both.
     * @param  ?bool  $signing  True for only the documents that must be signed, false for only those that need
     *                          not; null for both.
     * @param  ?string  $courseId  Only the documents the course of this id carries, in its order; null for any.
     * @param  ?string  $certificationId  Only the documents the certification of this id carries, in its order; null for any.
     * @return ListPage<Document>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function readable(Caller $caller, PageRequest $request, ?bool $inMenu, ?bool $signing = null, ?string $courseId = null, ?string $certificationId = null): ListPage|Refusal
    {
        /** @var ListPage<Document>|Refusal */
        return $this->pager->page($this->readableQuery($caller, $inMenu, $signing, $courseId, $certificationId), $request);
    }

    /**
     * The query of the documents the caller may read ({@see refusalToRead()}, without a steward's own reading),
     * filtered and in the list's order: the one list that a page of the documents and a document's place in it
     * both read. A caller who reads every document is given every one, retired ones among them. Anyone else is
     * given no retired document, and a token that carries no roles the documents for everyone alone. Who else
     * reads a document for a set is decided before any page is cut: every document of the list that is for a
     * set is asked of {@see ReadableDocuments::among()}, {@see ASK_BATCH} at a time, which asks the permission
     * function once for each key of {@see ReadableDocuments::askKeys()}, and the documents it keeps are a
     * condition of the query, so every page but the last is full.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?bool  $inMenu  True for only the documents listed in the menu, false for only those that are
     *                         not, a retired one among them; null for both.
     * @param  ?bool  $signing  True for only the documents that must be signed, false for only those that need
     *                          not; null for both.
     * @param  ?string  $courseId  Only the documents the course of this id carries, in its order; null for any.
     * @param  ?string  $certificationId  Only the documents the certification of this id carries, in its order; null for any.
     * @return Builder<Model>
     */
    public function readableQuery(Caller $caller, ?bool $inMenu, ?bool $signing = null, ?string $courseId = null, ?string $certificationId = null): Builder
    {
        $query = $this->listed($inMenu, $signing, $courseId, $certificationId);
        if ($this->readsEvery($caller)) {
            return $query;
        }
        $query->whereNull('documents.retired_at');
        $audienceColumn = $this->versions->keptOnDocument() ? 'documents.audience_set' : 'document_versions.audience_set';
        if (! TokenChoice::admits($caller, Permission::MessagesDocumentMineView, false)) {
            return $query->whereNull($audienceColumn);
        }

        /** @var list<Document> $forSets */
        $forSets = (clone $query)->whereNotNull($audienceColumn)->reorder('documents.id')->get()->all();
        $kept = [];
        foreach (array_chunk($forSets, self::ASK_BATCH) as $batch) {
            foreach ($this->readable->among($caller, $batch, $this->currentOf($batch)) as $document) {
                $kept[] = $document->id;
            }
        }

        return $query->where(static fn (Builder $read): Builder => $read->whereNull($audienceColumn)
            ->orWhereRaw('documents.id = any(?::bigint[])', ['{'.implode(',', $kept).'}']));
    }

    /**
     * Where a document stands in the list of documents the caller may read (docs/design.md ADM-1): the documents
     * before and after it under the list's own filters and order, its place and the total, as
     * {@see readableQuery()} keeps them, so nothing is filtered after the rows are read. The caller's list is
     * read as a derived table, so the title and the place a carrier gives, which the list's select names, are
     * plain columns the pager can compare. A document the list no longer keeps, or never gave the caller, keeps
     * its place by its own values of the order and is not in the list. In a list kept to what a course or a
     * certification carries, a document it does not carry has no place, and nothing is beside it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document, which the caller may read.
     * @param  ?bool  $inMenu  True for only the documents listed in the menu, false for only those that are not; null for both.
     * @param  ?bool  $signing  True for only the documents that must be signed, false for only those that need not; null for both.
     * @param  ?string  $courseId  Only the documents the course of this id carries, in its order; null for any.
     * @param  ?string  $certificationId  Only the documents the certification of this id carries, in its order; null for any.
     * @return Neighbors<Document>
     */
    public function neighbors(Caller $caller, Document $document, ?bool $inMenu, ?bool $signing = null, ?string $courseId = null, ?string $certificationId = null): Neighbors
    {
        $row = $this->listed(null, null, $courseId, $certificationId)->where('documents.id', $document->id)->first();
        if ($row === null) {
            /** @var Neighbors<Document> */
            return Neighbors::none();
        }
        $carried = $courseId !== null || $certificationId !== null;
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Document::query()->fromSub($this->readableQuery($caller, $inMenu, $signing, $courseId, $certificationId)->reorder(), 'documents');
        foreach (self::listOrder($carried) as $column) {
            $query->orderBy($column);
        }

        /** @var Neighbors<Document> */
        return $this->pager->neighbors($query, $row);
    }

    /**
     * One page of every document, retired ones included, in the order of {@see readable()}: the list as a caller
     * who reads every document is given it, and as the sample set reads it to find what it made before.
     *
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  ?bool  $inMenu  True for only the documents listed in the menu, false for only those that are
     *                         not, a retired one among them; null for both.
     * @param  ?bool  $signing  True for only the documents that must be signed, false for only those that need
     *                          not; null for both.
     * @param  ?string  $courseId  Only the documents the course of this id carries, in its order; null for any.
     * @param  ?string  $certificationId  Only the documents the certification of this id carries, in its order; null for any.
     * @return ListPage<Document>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function every(PageRequest $request, ?bool $inMenu = null, ?bool $signing = null, ?string $courseId = null, ?string $certificationId = null): ListPage|Refusal
    {
        /** @var ListPage<Document>|Refusal */
        return $this->pager->page($this->listed($inMenu, $signing, $courseId, $certificationId), $request);
    }

    /**
     * Whether a document's audience can still be chosen as it stands: for everyone, or a set whose part says
     * the plan or role it names can be chosen now. A document whose audience names a role since retired, or a
     * plan no longer on record, is shown to nobody but the admins who manage documents.
     *
     * @param  ?PeopleSetChoice  $audience  The audience; null for everyone.
     */
    public function audienceInUse(?PeopleSetChoice $audience): bool
    {
        return $audience === null || $this->sets->choosable($audience);
    }

    /**
     * Why an audience cannot be chosen: a set nobody answers, or one whose part says the plan or role it
     * names cannot be chosen now; null when it can, and for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  The audience; null for everyone.
     */
    private function refusalOfAudience(?PeopleSetChoice $audience): ?Refusal
    {
        if ($audience === null) {
            return null;
        }
        if (! in_array($audience->key, $this->sets->keys(), true)) {
            return self::unknownAudience('No part answers that set of people.');
        }

        return $this->sets->choosable($audience) ? null : self::unknownAudience('No '.($audience->key->recordType()->value ?? 'record').' in use has that id.');
    }

    /**
     * Whether any version of a document, the current one included, was written while the document was for a set
     * of people, or held files: every version of a document that must be signed is read by anyone, so signing
     * is never turned on over a text once kept from them. Who a document was for is read from the trail, under
     * every type it has named the document and its versions by; files from the versions' own record of them.
     *
     * @param  Document  $document  The document, locked.
     */
    private function hadFewerReadersOrFiles(Document $document): bool
    {
        $versions = DocumentVersion::query()->where('document_id', $document->id)->pluck('public_id', 'id')->all();
        if (DocumentVersionFile::query()->whereIn('document_version_id', array_keys($versions))->exists()) {
            return true;
        }

        return $this->trail->everHeld(['document', 'documentVersion', 'page', 'pageVersion'], [$document->public_id, ...array_values($versions)], 'audienceSet');
    }

    /**
     * The refusal of what only an admin who manages documents does to a document a steward writes as well: putting
     * it in the menu or taking it out, and retiring it. It is counted as the lock counts its own, and is the one
     * refusal at the records naming the permission to manage every document, which a steward does not hold, as an
     * id of none is answered them (SEC-10).
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function refusedToSteward(Caller $caller): Refusal
    {
        $this->refused->refusedPermission($caller->logName());

        return StandardRefusals::recordRefused(Permission::MessagesDocumentEdit);
    }

    /**
     * The refusal of signing on a document that cannot be signed as it stands.
     *
     * @param  string  $message  What the person cannot do, and what to do first.
     * @param  string  $devMessage  Why, for a developer.
     */
    private static function notSignable(string $message, string $devMessage): Refusal
    {
        return new Refusal(RefusalCode::DocumentNotSignable, $message, $devMessage);
    }

    /**
     * The refusal of an audience that names nothing on record.
     *
     * @param  string  $why  What is wrong with it.
     */
    private static function unknownAudience(string $why): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'That audience names nothing on record.', 'audience names a set or a record that is not on record.', ['audience' => $why]);
    }

    /**
     * Every document, each with the title of the version it stands at, kept to those listed in the menu or
     * those not as asked, and ordered by that title, then by when it was made. A document is listed while it
     * is not retired and says so; every document not retired is while the migration that keeps the property on
     * the document is pending. Kept to the documents that must be signed, or those that need not, as asked; no
     * document must be signed while the migration that keeps signing is pending.
     *
     * @param  ?bool  $inMenu  True for only the documents listed, false for only those that are not; null for both.
     * @param  ?bool  $signing  True for only the documents that must be signed, false for only those that need
     *                          not; null for both.
     * @param  ?string  $courseId  Only the documents the course of this id carries, ordered by its list; null for any.
     * @param  ?string  $certificationId  Only the documents the certification of this id carries, ordered by its
     *                                    list where no course is given; null for any.
     * @return Builder<Model>
     */
    private function listed(?bool $inMenu, ?bool $signing = null, ?string $courseId = null, ?string $certificationId = null): Builder
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Document::query()->join('document_versions', 'document_versions.document_id', '=', 'documents.id')
            ->select(['documents.*', 'document_versions.title as current_title']);
        DocumentVersions::newest($query->getQuery());
        $kept = $this->versions->keptOnDocument();
        if ($inMenu === true) {
            $query->whereNull('documents.retired_at');
            if ($kept) {
                $query->where('documents.in_menu', true);
            }
        } elseif ($inMenu === false) {
            $query->where(static function (Builder $notListed) use ($kept): void {
                $notListed->whereNotNull('documents.retired_at');
                if ($kept) {
                    $notListed->orWhere('documents.in_menu', false);
                }
            });
        }

        if ($signing !== null) {
            if ($this->signing->isThere()) {
                $query->where('documents.signing', $signing);
            } elseif ($signing) {
                $query->whereRaw('false');
            }
        }

        $carriedBy = array_filter(['course' => $courseId, 'certification' => $certificationId], static fn (?string $id): bool => $id !== null);
        if ($carriedBy !== [] && ! $this->attached->isThere()) {
            $query->whereRaw('false');
        }
        $ordered = false;
        foreach ($carriedBy as $type => $id) {
            if (! $this->attached->isThere()) {
                break;
            }
            $records = $type === 'course' ? 'courses' : 'certifications';
            $query->join("{$type}_documents", "{$type}_documents.document_id", '=', 'documents.id')
                ->join("{$records} as carrying_{$records}", "carrying_{$records}.id", '=', "{$type}_documents.{$type}_id")
                ->where("carrying_{$records}.public_id", $id);
            if (! $ordered) {
                // A list kept to what a record carries is in the record's order, and its cursor follows that place.
                $query->addSelect("{$type}_documents.position as carried_position");
                $ordered = true;
            }
        }

        foreach (self::listOrder($ordered) as $column) {
            $query->orderBy($column);
        }

        return $query;
    }

    /**
     * The columns the list of documents is ordered by, the one order its pages and a document's place in it both
     * keep: the place a course or a certification gives each, where the list is kept to what one carries, or
     * else the title of the version each stands at; then the row key, so the order is total. The first is a
     * name the list's select gives, and the last is qualified by the documents' own name, which the derived
     * table of a document's place takes as well.
     *
     * @param  bool  $carried  Whether the list is kept to what a course or a certification carries.
     * @return list<string>
     */
    private static function listOrder(bool $carried): array
    {
        return [$carried ? 'carried_position' : 'current_title', 'documents.id'];
    }

    /**
     * The refusal of a document for a set of people to a caller outside it, the permission function's own
     * words for a caller it does not ask (CNT-2): the set and the plan or role it names in a field of their
     * own, and the message names that plan or role by its name.
     *
     * @param  PeopleSetChoice  $audience  The set the document is for.
     */
    private function outside(PeopleSetChoice $audience): Refusal
    {
        $words = match ($audience->key) {
            PeopleSetKey::OnPlan => 'members on the plan '.$this->names->shown('planId', (string) $audience->recordId),
            PeopleSetKey::RoleHolders => 'the holders of the role '.$this->names->shown('roleId', (string) $audience->recordId),
            PeopleSetKey::CertificationHolders => 'the holders of the certification '.$this->names->shown('certificationId', (string) $audience->recordId),
            PeopleSetKey::GoodStanding, PeopleSetKey::GoodStandingOrGrace, PeopleSetKey::EventRegistrants, PeopleSetKey::Instructors, PeopleSetKey::CompletedCourse, PeopleSetKey::CourseRegistrants => $audience->key->words(),
        };

        return new Refusal(RefusalCode::AudienceExcludes, "This is for {$words}.", "The record is for the set {$audience->key->value}, and the caller is not in it.", audience: $audience);
    }
}
