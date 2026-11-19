<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentFile;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Portal\DocumentMarks;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}`: one document as it stands, whoever it is for (docs/design.md CNT-1,
 * CNT-3, CNT-4, CNT-7, readDocument), on its Overview tab. The main column holds its Text, drawn as
 * members see it from the server's marks into markup of the frontend's own, so nothing its writer typed
 * becomes markup (SEC-19), with the version it stands at and when that was saved, and Edit; and its Files,
 * each a link that saves it, with the mark that puts it in the text. The side holds Who can read it, with
 * Change and the warning where the plan, role or certification it is for is gone, and Where it is shown,
 * with the one button that adds it to the menu or removes it. A deleted document offers none of these, and
 * says it is listed nowhere. Each control is drawn disabled where the document says the person may not
 * change it (`yours.mayChange`). Versions leads to every version of it.
 *
 * Every press acts in place (public/assets/parts.js): Edit's save redraws the head and the text
 * ({@see self::TEXT}); a file added or removed redraws the files and the text, which shows them
 * ({@see self::FILES}), with a refusal of Remove in the files' card; Change redraws who can read it
 * ({@see self::AUDIENCE}); Add to the menu and Remove from the menu redraw where it is shown
 * ({@see self::MENU}), with a refusal in that card. Delete goes on to the list, a page of its own.
 */
final readonly class ShowDocument
{
    /** The parts a new version redraws: the head, with its title, and the text, with its version. */
    public const string TEXT = 'documentHead documentText';

    /** The parts a file added or removed redraws: the files, and the text that shows them, with its version. */
    public const string FILES = 'documentFiles documentText';

    /** The part a change of who can read it redraws. */
    public const string AUDIENCE = 'documentAudience';

    /** The part a change of whether it is in the menu redraws. */
    public const string MENU = 'documentMenu';

    /** The page's title where the API refuses it. */
    public const string TITLE = 'Document';

    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentAudiences  $audiences  The name of the plan, role or certification it is for.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentAudiences $audiences,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(string $documentId): Response
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every document, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->pages->refusedPage($document, 'readDocument', self::TITLE);
        }

        return new Response($this->views->make('admin.documents.show', [
            'document' => $document,
            'names' => $this->audiences->names([$document->audience]),
            'blocks' => DocumentMarks::blocks($document->body ?? '', array_map(static fn (DocumentFile $file): string => $file->id, $document->files ?? [])),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $document->files ?? []), 'file', 'id'),
        ])->render());
    }
}
