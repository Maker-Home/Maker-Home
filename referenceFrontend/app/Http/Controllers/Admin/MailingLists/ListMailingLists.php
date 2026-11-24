<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/mailingLists`: the Mailing lists page (docs/design.md MSG-3, MIG-25): a page of the API's
 * list, each list with its type, how many it reaches now and its status, its name a link to its page.
 * New mailing list opens the form in a modal, and is drawn disabled where the person may not manage
 * lists. Its pager redraws the list in place ({@see self::PART}). It opens only for a person whose role
 * views the lists ({@see AdminAnswers::unlessRoleGives()}), since the API's list is open to anyone.
 */
final readonly class ListMailingLists
{
    /** The part of the page the pager and a save redraw: the list with its pager. */
    public const string PART = 'mailingListsList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesMailingListView, 'Mailing lists');
        if ($unopened !== null) {
            return $unopened;
        }
        $cursor = FormInput::query($request, 'cursor');
        $lists = $this->api->listMailingLists(cursor: $cursor);
        if ($lists instanceof Refusal) {
            return $this->pages->refusedPage($lists, 'listMailingLists', 'Mailing lists');
        }

        return new Response($this->views->make('admin.mailingLists.index', [
            'lists' => $lists,
            'mayManage' => $this->access->holds(PermissionKey::MessagesListManage),
        ])->render());
    }
}
