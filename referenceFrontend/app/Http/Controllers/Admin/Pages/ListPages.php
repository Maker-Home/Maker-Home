<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentAudience;
use App\ApiClient\ManagedDocumentHeading;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages`: the Pages screen (docs/design.md CNT-1, CNT-4, listManagedDocuments): every page, the
 * first made first, deleted ones included, a page of the API's list at a time. Each row names the page,
 * with a link to it, who can see it, the version it stands at and when that was saved, and whether it is
 * shown, shown to nobody because the plan or role it is for is gone, or deleted. The names of the plans
 * and roles the rows name are read only where a row names one ({@see PageAudiences}). Create page, which
 * opens its form in a modal, is drawn disabled for a person who may not manage pages.
 */
final readonly class ListPages
{
    /** The page's title. */
    public const string TITLE = 'Pages';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PageAudiences  $audiences  The names of the plans and roles the rows name.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PageAudiences $audiences,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $list = $this->api->listManagedDocuments($cursor);
        if ($list instanceof Refusal) {
            return $this->pages->refusedPage($list, 'listManagedDocuments', self::TITLE);
        }

        return new Response($this->views->make('admin.pages.index', [
            'list' => $list,
            'cursor' => $cursor,
            'names' => $this->audiences->names(array_map(static fn (ManagedDocumentHeading $heading): ?DocumentAudience => $heading->audience, $list->items)),
            'mayManage' => $this->access->holds(PermissionKey::MessagesDocumentManage),
        ])->render());
    }
}
