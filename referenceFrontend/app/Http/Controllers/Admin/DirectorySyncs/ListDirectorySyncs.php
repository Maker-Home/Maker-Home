<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/directorySyncs`: the Directory sync page (docs/design.md SLK-4): a page of the directory
 * syncs as listDirectorySyncs answers them, each with the part of the directory it follows, its channel
 * named with its chat service, whether it removes people, when it last synced and its status, with Stop
 * syncing on each row. Add a directory sync opens the form in a modal; it is drawn disabled where no chat
 * plugin that syncs channels is enabled ({@see DirectorySyncTransports}). Add and Stop syncing are drawn
 * disabled where the person may not manage directory syncs. A refused read of the syncs is drawn in the
 * list's place; a refused read of the sets leaves a part the frontend does not know named by its key in
 * words. The pager, a save and a stop redraw the list in place ({@see self::PART}).
 */
final readonly class ListDirectorySyncs
{
    /** The part of the page the pager, a save and a delete redraw: the list with its pager. */
    public const string PART = 'directorySyncsList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, in their words.
     * @param  DirectorySyncTransports  $services  The chat services that sync channels.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A refused read, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private DirectorySyncTransports $services,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $syncs = $this->api->listDirectorySyncs(cursor: FormInput::query($request, 'cursor'));
        $sets = $this->choices->sets();

        return new Response($this->views->make('admin.directorySyncs.index', [
            'syncs' => $syncs instanceof Refusal ? $this->refusals->forPerson($syncs, 'listDirectorySyncs') : $syncs,
            'sets' => $sets instanceof ShownRefusal ? [] : $sets,
            'services' => $this->services->orNone(),
            'mayManage' => $this->access->holds(PermissionKey::MessagesDirectorySyncManage),
        ])->render());
    }
}
