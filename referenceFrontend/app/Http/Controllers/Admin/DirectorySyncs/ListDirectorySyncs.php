<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiPool;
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
 * syncing on each row. Add a directory sync leads to its page; it is drawn disabled where no chat
 * plugin that syncs channels is enabled ({@see DirectorySyncTransports}). Add and Stop syncing are drawn
 * disabled where the person may not manage directory syncs. A refused read of the syncs is drawn in the
 * list's place; a refused read of the sets leaves a part the frontend does not know named by its key in
 * words. The pager and a stop redraw the list in place ({@see self::PART}).
 */
final readonly class ListDirectorySyncs
{
    /** The part of the page the pager and a delete redraw: the list with its pager. */
    public const string PART = 'directorySyncsList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  MailingListChoices  $choices  The sets of people, in their words.
     * @param  DirectorySyncTransports  $services  The chat services that sync channels.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A refused read, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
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
        $this->access->token();
        $askedSyncs = $this->pool->listDirectorySyncs(cursor: FormInput::query($request, 'cursor'), returnTotalSize: true);
        $askedSets = $this->choices->askSets();
        $askedServices = $this->services->ask();
        $syncs = $askedSyncs->answer();
        $sets = $this->choices->sets($askedSets);

        return new Response($this->views->make('admin.directorySyncs.index', [
            'syncs' => $syncs instanceof Refusal ? $this->refusals->forPerson($syncs, 'listDirectorySyncs') : $syncs,
            'sets' => $sets instanceof ShownRefusal ? [] : $sets,
            'services' => $this->services->orNone($askedServices),
            'mayAdd' => $this->access->mayCall('createDirectorySync'),
        ])->render());
    }
}
