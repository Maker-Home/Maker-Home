<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\DocumentFile;
use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}`: one document as it stands, whoever it is for (docs/design.md CNT-1,
 * CNT-3, CNT-4, CNT-7, AGR-1, AGR-3, readDocument), on its Overview tab. The main column holds its Text,
 * drawn as its version is drawn ({@see VersionBody}), with the marks into markup of the frontend's own, so
 * nothing its writer typed becomes markup (SEC-19), or as typed, with the version it stands at and when
 * that was saved, and Edit, which for an agreement reads Publish version and the number it publishes; and
 * its Files, each a link that saves it, with the mark that puts it in the text. The side holds Who can
 * read it, with Change and the warning where the plan, role or certification it is for is gone; Where it
 * is shown, with the one button that adds it to the menu or removes it; and Signing, whether it must be
 * signed with its terms, with Require signing, or Change signing and Stop requiring signing, each drawn
 * disabled for a person who may not manage agreements. An agreement is read by everyone and holds no
 * file, so its Change and its Add file are drawn disabled with the words that say so. A deleted document
 * offers none of these, and says it is listed nowhere. Each other control is drawn disabled where the
 * document says the person may not change it (`yours.mayChange`), and Delete and the menu's button also
 * where the person's roles do not manage documents, or, on an agreement, agreements
 * ({@see DocumentScreen::managesIt()}), as for an area's steward, who writes the documents of
 * their certifications and opens this page for them ({@see DocumentScreen::opened()}). Where it is shown
 * says, under the menu's line, each course and certification that carries it, each a link to its page.
 * Versions leads to every version of it.
 *
 * Every press acts in place (public/assets/parts.js). Each form of the page that changes the document
 * carries its version tag as the page read it (App\Support\Admin\RecordTags), and every press that changes
 * the document changes that tag, so each press redraws, beside what it changed, every part that holds such
 * a form (the head, with Delete; Where it is shown; Signing), and a second press sends the new tag. Edit's
 * save redraws the head and the text ({@see self::TEXT}); a file added or removed redraws the files and
 * the text, which shows them ({@see self::FILES}), with a refusal of Remove in the files' card; Change
 * redraws who can read it ({@see self::AUDIENCE}); Add to the menu and Remove from the menu redraw where it
 * is shown ({@see self::MENU}), with a refusal in that card; Require signing, Change signing and Stop requiring
 * signing redraw every card ({@see self::SIGNING}), with a refusal of Stop requiring signing in the Signing
 * card. Delete goes on to the list, a page of its own.
 *
 * A document that is a link (`linkAddress`) is never signed and holds no file: in place of its text it
 * shows its whole address and Open link, which opens it in a new tab, and it draws neither Files, nor
 * Signing, nor Add file; the parts of Files and Signing are left empty, so its presses name the same
 * parts as any document's.
 */
final readonly class ShowDocument
{
    /** The parts a new version redraws: the head, with its title, and the text, with its version, and the cards that hold a form of the document. */
    public const string TEXT = 'documentHead documentText documentMenu documentSigning';

    /** The parts a file added or removed redraws: the files, and the text that shows them, with its version, and the parts that hold a form of the document. */
    public const string FILES = 'documentHead documentFiles documentText documentMenu documentSigning';

    /** The parts a change of who can read it redraws: that card, and the parts that hold a form of the document. */
    public const string AUDIENCE = 'documentHead documentAudience documentMenu documentSigning';

    /** The parts a change of whether it is in the menu redraws: that card, and the parts that hold a form of the document. */
    public const string MENU = 'documentHead documentMenu documentSigning';

    /** The part that says whether it must be signed, with its terms. */
    public const string SIGNING_CARD = 'documentSigning';

    /**
     * The parts a change of whether it must be signed redraws: every card, and the head, since an agreement
     * holds no file and is read by everyone.
     */
    public const string SIGNING = 'documentHead documentText documentFiles documentAudience documentMenu documentSigning';

    /** Why Change cannot be pressed on an agreement. */
    public const string READ_BY_EVERYONE = 'An agreement is read by everyone.';

    /** Why Add file cannot be pressed on an agreement, and what its Files card says. */
    public const string NO_FILES = 'An agreement has no files.';

    /** The page's title where the API refuses it. */
    public const string TITLE = 'Document';

    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person, the document's read, whether they may delete it and change its menu, and where its head leads back to.
     * @param  DocumentAudiences  $audiences  The name of the plan, role or certification it is for.
     * @param  CurrentPerson  $access  Whether the person's roles manage agreements, which the Signing card's presses ask.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentAudiences $audiences,
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(string $documentId): Response
    {
        // The reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now, or for a person the document says may change it.
        $document = $this->screen->opened($documentId, self::TITLE);
        if ($document instanceof Response) {
            return $document;
        }

        return new Response($this->views->make('admin.documents.show', [
            'document' => $document,
            'names' => $this->audiences->names([$document->audience]),
            'text' => VersionBody::of($document->body ?? '', $document->bodyFormat, array_map(static fn (DocumentFile $file): string => $file->id, $document->files ?? []), $document->pdf === null ? null : VersionPdf::of($document->id, $document->version, $document->title, $document->pdf, $document->signing !== null)),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $document->files ?? []), 'file', 'id'),
            'mayManageSigning' => $this->access->holds(PermissionKey::MembersAgreementManage),
            'managesIt' => $this->screen->managesIt($document),
            'back' => $this->screen->backTo($document),
        ])->render());
    }
}
