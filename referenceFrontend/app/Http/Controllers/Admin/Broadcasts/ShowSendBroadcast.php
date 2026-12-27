<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiPool;
use App\ApiClient\BroadcastInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/broadcasts/{broadcastId}/send`: the window that sends a broadcast, read fresh each time it
 * opens, since a broadcast is the one thing that can write to every member at once (MSG-4, MSG-5, MSG-7,
 * API-10).
 *
 * Before anything is sent it says how many each channel reaches now, from the server's counts alone, or
 * that they could not be counted, and asks when. Send in More on the broadcast's page opens it in a modal,
 * and it is a page of its own with script off; it keeps the place that page was opened from.
 */
final readonly class ShowSendBroadcast
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  AdminResponses  $pages  The page when the API refuses.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the place the broadcast's page was opened from.
     * @param  string  $broadcastId  The broadcast's id, from the path.
     */
    public function __invoke(Request $request, string $broadcastId): Response
    {
        $this->access->token();
        $broadcast = $this->pool->readBroadcast($broadcastId, BroadcastInclude::MailingLists->value)->answer();
        if ($broadcast instanceof Refusal) {
            return $this->pages->refusedPage($broadcast, 'readBroadcast', 'Send the broadcast');
        }
        $lists = BroadcastInput::lists($this->pool, $broadcast);
        if ($lists instanceof Refusal) {
            return $this->pages->refusedPage($lists, 'listBroadcastMailingLists', 'Send the broadcast');
        }

        return new Response($this->views->make('admin.broadcasts.send', [
            'broadcast' => $broadcast,
            'broadcastLists' => $lists,
            'reach' => BroadcastWords::reach($broadcast),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
