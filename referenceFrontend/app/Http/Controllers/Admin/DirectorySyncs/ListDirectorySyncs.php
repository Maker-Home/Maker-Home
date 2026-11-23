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
 * `GET /admin/directorySyncs`: the Channels page (docs/design.md SLK-4): a page of the directory syncs as
 * listDirectorySyncs answers them, each with the people it follows in the words listPeopleSets gives,
 * whether it removes people, when it last synced and its status, with Delete on each row. Add a channel
 * opens the form in a modal. Add and Delete are drawn disabled where the person may not manage channels.
 * A refused read of the channels is drawn in the list's place; a refused read of the sets names each set
 * by its key in words. The pager, a save and a delete redraw the list in place ({@see self::PART}).
 */
final readonly class ListDirectorySyncs
{
    /** The part of the page the pager, a save and a delete redraw: the list with its pager. */
    public const string PART = 'channelsList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, in their words.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A refused read, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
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
        $channels = $this->api->listDirectorySyncs(cursor: FormInput::query($request, 'cursor'));
        $sets = $this->choices->sets();

        return new Response($this->views->make('admin.directorySyncs.index', [
            'channels' => $channels instanceof Refusal ? $this->refusals->forPerson($channels, 'listDirectorySyncs') : $channels,
            'sets' => $sets instanceof ShownRefusal ? [] : $sets,
            'mayManage' => $this->access->holds(PermissionKey::MessagesDirectorySyncManage),
        ])->render());
    }
}
