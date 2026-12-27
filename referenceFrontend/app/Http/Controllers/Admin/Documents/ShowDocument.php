<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\Document;
use App\ApiClient\DocumentBodyFormat;
use App\ApiClient\DocumentFile;
use App\ApiClient\DocumentVersion;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}`: one document's page, which is its form, for a text, a link and an
 * agreement alike, under its head, in three sections: Details, the form; Files; and Versions (CNT-1, CNT-3,
 * CNT-4, CNT-7, AGR-1, AGR-3, ADM-1).
 *
 * Opened from the list of documents, its head steps through that list, the neighbors asked in the round
 * after the document is given, for a person the list opens for, and Back leads to the list as it was
 * filtered and paged; opened any other way, Back alone leads to the list with nothing set, or, for a
 * writer who cannot open the list, to the certification that carries the document, by its name. Every
 * link and form of the page that comes back to it carries the list's address, so a press keeps its
 * stepping. An agreement's text is no field: it is drawn as members read it, with Publish version N, a
 * link to its own page, since a version of an agreement takes effect at once and cannot be taken back.
 * Each field is drawn disabled with the kit's sentence where the person may not change it, by what the
 * document's answer says the person may do and the permissions their roles hold; a group drawn disabled
 * is not sent, and the save does not read it. Save is drawn disabled with the kit's sentence where no
 * field is open to the person, and a deleted document is the same page with every field disabled and Save
 * saying why. A file is a record of its own: its press redraws its card, the version's line, the versions
 * and the head and never the form, so what is typed stays as typed and nothing is asked; the head's script
 * then takes the document's new version tag into the form, and the editor offers a file added at once,
 * reading the list from the card. A link holds no file, and draws no card. The versions' pager and a
 * delete redraw the list alone. The page reads who is calling first, then, in one round, the
 * organization, the document and the page of its versions, then the list's neighbors where the address
 * carries the list, and then, only where who can read it is drawn to choose from (not deleted, and the
 * person may change it), the plans, roles and certifications its lists name, together; otherwise its
 * audience names the one it is for, and nothing more is read. Drawn after a refusal of Save, the form
 * holds what was typed and the tag it was sent with; after Preview, which saves nothing and comes back
 * here with what was typed, it holds what was typed and the tag it was sent with, the head marked as
 * holding changes, and the text as members will read it over the editor.
 */
final readonly class ShowDocument
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = DocumentForm::FORM_ID;

    /** The part that holds the form. */
    public const string FORM_PART = 'documentDetails';

    /** The parts Save and Discard redraw: the head, the form, the files and the versions. */
    public const string DETAILS = 'documentHead documentDetails documentFiles versionsList';

    /**
     * The parts a file added or removed redraws: the head, with Delete's tag, the files, the version's line
     * and the versions, and never the form, which stays as typed.
     */
    public const string FILES = 'documentHead documentFiles documentVersionLine versionsList';

    /** The part that lists the versions, which its pager redraws alone. */
    public const string VERSIONS = 'versionsList';

    /** Why nothing of a deleted document can be changed, where Save is drawn disabled. */
    public const string DELETED = "A deleted document can't be changed.";

    /** The page's title where the API refuses it. */
    public const string TITLE = 'Document';

    /** The name of the answer Preview keeps for the page it goes back to. */
    public const string PREVIEWED = 'documentPreview';

    /** The query field of the cursor of the page of the versions. */
    public const string CURSOR = 'cursor';

    /** How many versions stay in view on the page that holds the current one: the current and those just before it. */
    public const int NEWEST_SHOWN = 4;

    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person, the document's read, whether their roles manage it, and where its head leads back to.
     * @param  DocumentAudiences  $audiences  The plans, roles and certifications to choose from.
     * @param  RefusalsForPeople  $refusals  A refusal of the versions, as their card says it.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  ApiPool  $pool  The request's reads, which send the read of the neighbors.
     * @param  IdempotencyKeys  $keys  The key the form publishes a version under.
     * @param  AdminFeedback  $feedback  What was saved before a later call was refused.
     * @param  UrlGenerator  $urls  The address on the frontend each of the document's pictures is drawn from.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentAudiences $audiences,
        private RefusalsForPeople $refusals,
        private Stepping $stepping,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * A page of the versions split for the card: on the page that holds the current version, those before the
     * current one and the few before it, folded under Show older versions, and the rest in view; on any other
     * page, which the person paged to, none folded (AGR-1).
     *
     * @param  list<DocumentVersion>  $versions  The page, the first first.
     * @param  int  $current  The number of the version the document stands at.
     * @return array{list<DocumentVersion>, list<DocumentVersion>} The folded, then those in view.
     */
    public static function folded(array $versions, int $current): array
    {
        $at = array_find_key($versions, static fn (DocumentVersion $version): bool => $version->number === $current);
        if ($at === null) {
            return [[], $versions];
        }
        $from = max(0, $at - self::NEWEST_SHOWN + 1);

        return [array_slice($versions, 0, $from), array_slice($versions, $from)];
    }

    /**
     * The list a document's page was opened from, as its address carries it, so a page a press of it comes
     * back to keeps its way back and its stepping: each link and form of the page, and of
     * the forms it opens, carries it, and each press's answer leads back with it.
     *
     * @param  Request  $request  The page's or the form's request.
     * @return array<string, string> The list's address, where given.
     */
    public static function fromList(Request $request): array
    {
        $given = FormInput::query($request, ListUrl::FIELD);

        return $given !== null && strlen($given) <= ListUrl::LENGTH ? [ListUrl::FIELD => $given] : [];
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the page of the versions, the list's address and what the last sending of the form left.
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
        [$document, $versions, $carriers] = $read;
        $back = $this->screen->backTo($carriers);
        // The neighbors are read once the document is given, and only for a person the list itself opens for.
        $asked = $this->screen->unopened(self::TITLE) === null ? $this->stepping->ask($request, DocumentsList::ROUTE, DocumentsList::OPERATION, $documentId, 'admin.documents.show', 'documentId') : null;
        if ($asked !== null) {
            $this->pool->send();
        }
        $fieldsOpen = $this->screen->fieldsOpen($document);
        // The three lists are read only where who can read it is drawn to choose from; otherwise the audience names the one it is for.
        $choices = $fieldsOpen['audience'] ? $this->audiences->choices() : self::chosenOnly($document);
        $fileIds = array_map(static fn (DocumentFile $file): string => $file->id, $document->files ?? []);
        $typedBody = $request->old(DocumentInput::BODY);
        $typedTitle = $request->old(DocumentInput::TITLE);
        $previewed = $this->feedback->kept(self::PREVIEWED) !== null && is_string($typedBody);

        return new Response($this->views->make('admin.documents.show', [
            'document' => $document,
            'documentCarriers' => $carriers,
            'certification' => null,
            'choices' => $choices,
            'text' => VersionBody::of($document->body ?? '', $document->bodyFormat, $fileIds, $document->pdf === null ? null : VersionPdf::of($document->id, $document->version, $document->title, $document->pdf, $document->signing !== null)),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $document->files ?? []), 'file', 'id'),
            'editorFiles' => $this->editorFiles($document),
            'olderFormat' => $document->linkUrl === null && in_array($document->bodyFormat, [DocumentBodyFormat::Marks, DocumentBodyFormat::Plain], true),
            'input' => DocumentInput::fromDocument($document),
            'preview' => $previewed ? VersionBody::of(str_replace(["\r\n", "\r"], "\n", $typedBody), DocumentForm::SAVED_FORMAT, $fileIds) : null,
            'previewTitle' => is_string($typedTitle) ? $typedTitle : $document->title,
            'etag' => RecordTags::forForm($request, DocumentForm::FORM, $document->etag),
            'idempotencyKey' => $this->keys->forForm($request, DocumentForm::FORM),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'fieldsOpen' => $fieldsOpen,
            'saveWhyOff' => $document->retiredAt !== null ? self::DELETED : (in_array(true, $fieldsOpen, true) ? null : NoPermission::WORDS),
            'steps' => $this->stepping->drawn($asked) ?? Steps::backAlone($back['href'], $back['label']),
            'fromList' => self::fromList($request),
            'versions' => $versions instanceof Refusal ? $this->refusals->forPerson($versions, 'listDocumentVersions') : $versions,
            'cursor' => $cursor,
        ])->render());
    }

    /**
     * What who can read it is drawn with where it is not drawn to choose from: each list holding only the
     * plan, role or certification it is for, by the name its audience gives, so the choice drawn disabled
     * still names it.
     *
     * @param  Document  $document  The document, as it was read.
     * @return array{plans: array<string, string>, roles: array<string, string>, certifications: array<string, string>}
     */
    private static function chosenOnly(Document $document): array
    {
        $record = $document->audience?->record;
        $set = $document->audience?->set;
        $only = static fn (PeopleSetKey $key): array => $record !== null && $set === $key ? [$record->id => $record->name] : [];

        return ['plans' => $only(PeopleSetKey::OnPlan), 'roles' => $only(PeopleSetKey::RoleHolders), 'certifications' => $only(PeopleSetKey::CertificationHolders)];
    }

    /**
     * The document's files as the editor offers them to insert: each its id, its name, whether it is a
     * picture, and for a picture the path on the frontend it is drawn from, which the editor draws it from
     * and from nowhere else.
     *
     * @param  Document  $document  The document.
     * @return list<array{id: string, name: string, picture: bool, address: ?string}>
     */
    public function editorFiles(Document $document): array
    {
        return array_map(fn (DocumentFile $file): array => [
            'id' => $file->id,
            'name' => $file->name,
            'picture' => DocumentWords::isPicture($file->type),
            'address' => DocumentWords::isPicture($file->type) ? $this->urls->route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $file->id], false) : null,
        ], $document->files ?? []);
    }
}
