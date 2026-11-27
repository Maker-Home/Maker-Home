<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\DocumentFile;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}`: one document as it stands, whoever it is for (docs/design.md CNT-1,
 * CNT-3, CNT-4, CNT-7, AGR-1, AGR-3, readDocument), one page in two sections under its head, Overview and
 * Versions. The Overview's main column holds its Text,
 * drawn as its version is drawn ({@see VersionBody}), so nothing its writer typed becomes markup (SEC-19),
 * with the version it stands at and when that was saved, and the document's one Edit, which for an
 * agreement reads Publish version and the number it publishes; and its Files, each a link that saves it,
 * with the mark that puts it in the text. The side holds Who can read it, with the warning where the plan,
 * role or certification it is for is gone; Where it is shown, whether it is in the menu, and each course
 * and certification that carries it, each a link to its page; and Signing, whether it must be signed with
 * its terms, with Require signing, or Change signing and Stop requiring signing, each drawn disabled for a
 * person who may not manage agreements. An agreement holds no file, so its Add file is drawn disabled with
 * the words that say so. A deleted document offers none of these, and says it is listed nowhere. Each
 * other control is drawn disabled where the document says the person may not change it
 * (`yours.mayChange`), and Delete also where the person's roles do not manage documents, or, on an
 * agreement, agreements ({@see DocumentScreen::managesIt()}), as for an area's steward, who writes the
 * documents of their certifications and opens this page for them ({@see DocumentScreen::opened()}).
 * The Versions section lists every version of it, the first first, a page of the API's list at a time
 * (listDocumentVersions), each a link to the version, read only; its pager leads to this page's own
 * address with the list's cursor (`cursor`), and redraws the list alone ({@see self::VERSIONS}). The
 * document and the page of its versions are read together, in one round
 * ({@see DocumentScreen::openedWithVersions()}); a refusal of the versions is said in their card.
 *
 * Edit holds the title, the text, who can read it and whether it is in the menu, saved together
 * ({@see ChangeDocument}). The forms that stay beside it each have their reason: a file is a row of its
 * own, added or removed at once, and its bytes are another record; signing makes the document an
 * agreement that people must sign and that can hold a membership, and its turning off is refused while a
 * certification requires it, so each is an act of its own; Delete is an act.
 *
 * Every press acts in place (public/assets/parts.js). Each form of the page that changes the document
 * carries its version tag as the page read it (App\Support\Admin\RecordTags), and every press that changes
 * the document changes that tag, so each press redraws, beside what it changed, every part that holds such
 * a form (the head, with Delete; Signing), and a press that publishes a version redraws the versions. The Edit of a text is a page of its own at the full width, which
 * goes back to this page; the Edit of a link is opened in a modal, whose save redraws the head, the link and
 * the cards it sets ({@see self::TEXT}); a file added or removed redraws the files and the text, which
 * shows them ({@see self::FILES}), with a refusal of Remove in the files' card; Require signing, Change
 * signing and Stop requiring signing redraw every card ({@see self::SIGNING}), with a refusal of Stop
 * requiring signing in the Signing card. Delete goes on to the list, a page of its own.
 *
 * A document that is a link (`linkAddress`) is never signed and holds no file: in place of its text it
 * shows its whole address and Open link, which opens it in a new tab, and it draws neither Files, nor
 * Signing, nor Add file; the parts of Files and Signing are left empty, so its presses name the same
 * parts as any document's.
 */
final readonly class ShowDocument
{
    /** The part that lists the versions, which its pager redraws alone. */
    public const string VERSIONS = 'versionsList';

    /** The parts the Edit of a link redraws: the head, with its title, the link, with its version, who can read it, where it is shown, the card that holds a form of the document, and the versions, which it adds to. */
    public const string TEXT = 'documentHead documentText documentAudience documentMenu documentSigning versionsList';

    /** The parts a file added or removed redraws: the files, and the text that shows them, with its version, the parts that hold a form of the document, and the versions, which it adds to. */
    public const string FILES = 'documentHead documentFiles documentText documentSigning versionsList';

    /** The part that says whether it must be signed, with its terms. */
    public const string SIGNING_CARD = 'documentSigning';

    /**
     * The parts a change of whether it must be signed redraws: every card, and the head, since an agreement
     * holds no file and is read by everyone, and the versions, whose day to sign again by an agreement shows.
     */
    public const string SIGNING = 'documentHead documentText documentFiles documentAudience documentMenu documentSigning versionsList';

    /** Why who can read an agreement cannot be chosen in its Edit. */
    public const string READ_BY_EVERYONE = 'An agreement is read by everyone.';

    /** Why Add file cannot be pressed on an agreement, and what its Files card says. */
    public const string NO_FILES = 'An agreement has no files.';

    /** The page's title where the API refuses it. */
    public const string TITLE = 'Document';

    /** The query field of the cursor of the page of the versions. */
    public const string CURSOR = 'cursor';

    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person, the document's read, whether they may delete it and change its menu, and where its head leads back to.
     * @param  DocumentAudiences  $audiences  The name of the plan, role or certification it is for.
     * @param  RefusalsForPeople  $refusals  A refusal of the versions, as their card says it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentAudiences $audiences,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the page of the versions.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response
    {
        // The reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now, or for a person the document says may change it.
        $cursor = FormInput::query($request, self::CURSOR);
        $read = $this->screen->openedWithVersions($documentId, self::TITLE, $cursor);
        if ($read instanceof Response) {
            return $read;
        }
        [$document, $versions] = $read;

        return new Response($this->views->make('admin.documents.show', [
            'document' => $document,
            'names' => $this->audiences->names([$document->audience]),
            'text' => VersionBody::of($document->body ?? '', $document->bodyFormat, array_map(static fn (DocumentFile $file): string => $file->id, $document->files ?? []), $document->pdf === null ? null : VersionPdf::of($document->id, $document->version, $document->title, $document->pdf, $document->signing !== null)),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $document->files ?? []), 'file', 'id'),
            'back' => $this->screen->backTo($document),
            'versions' => $versions instanceof Refusal ? $this->refusals->forPerson($versions, 'listDocumentVersions') : $versions,
            'cursor' => $cursor,
        ])->render());
    }
}
