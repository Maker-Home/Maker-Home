<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\Document;
use App\ApiClient\DocumentAudience;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents`: the Documents screen (docs/design.md CNT-1, CNT-4, CNT-7, listDocuments): every
 * document, by title, deleted ones included, a page of the API's list at a time. Each row names the
 * document, with a link to it, who can read it, whether it is in the menu, whether it must be signed, the
 * version it stands at and when that was saved, and whether it is shown, shown to nobody because the plan,
 * role or certification it is for is gone, or deleted. Over the list stands the list's bar
 * ({@see ListBars}) with its one filter, Signing ({@see DocumentsList}), which redraws the list in place.
 * The names of the plans, roles and certifications the rows name are read only where a row names one
 * ({@see DocumentAudiences}). Create document, which opens its form in a modal, is drawn disabled for a
 * person who may not manage documents, with the kit's words, or, for one who manages agreements, words
 * that say an agreement is made from a document someone who manages documents creates
 * ({@see self::AGREEMENTS_ONLY}). It opens only for a person whose role reads every document
 * ({@see AdminAnswers::unlessRoleGives()}).
 */
final readonly class ListDocuments
{
    /** The page's title. */
    public const string TITLE = 'Documents';

    /** Why Create document cannot be pressed by a person who manages agreements and not documents. */
    public const string AGREEMENTS_ONLY = 'You can\'t create documents. Someone who manages documents creates it, then you can require signing on its page.';

    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person.
     * @param  DocumentsList  $documents  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  DocumentAudiences  $audiences  The names of the plans, roles and certifications the rows name.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentsList $documents,
        private ListRegistry $lists,
        private ListBars $bars,
        private DocumentAudiences $audiences,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filter and the list's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now.
        $unopened = $this->screen->unopened(self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(DocumentsList::ROUTE);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $page = $this->documents->page($query);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, 'listDocuments', self::TITLE);
        }

        return new Response($this->views->make('admin.documents.index', [
            'list' => $page,
            'bar' => $this->bars->bar($list, $query),
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
            'names' => $this->audiences->names(array_map(static fn (Document $heading): ?DocumentAudience => $heading->audience, $page->items)),
            'mayManage' => $this->access->holds(PermissionKey::MessagesDocumentManage),
            'createWords' => ! $this->access->holds(PermissionKey::MessagesDocumentManage) && $this->access->holds(PermissionKey::MembersAgreementManage) ? self::AGREEMENTS_ONLY : NoPermission::WORDS,
        ])->render());
    }
}
