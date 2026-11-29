<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/broadcasts/{broadcastId}/send`: the window that sends a broadcast (docs/design.md MSG-4, MSG-5, MSG-7,
 * API-10), read fresh from `readBroadcast` each time it opens, since a broadcast is the one thing that can write
 * to every member at once. Before anything is sent it says how many each channel reaches now, from the
 * server's counts alone ({@see BroadcastWords::reach()}), or that they could not be counted, and asks when:
 * Now or At a set time, with the date and time in the organization's time. Its press is Send now or
 * Schedule, as When is chosen. Send in More on the broadcast's page opens it in a modal, and it is a page of
 * its own with script off; it keeps the place that page was opened from.
 */
final readonly class ShowSendBroadcast
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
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
        $broadcast = $this->api->readBroadcast($broadcastId);
        if ($broadcast instanceof Refusal) {
            return $this->pages->refusedPage($broadcast, 'readBroadcast', 'Send the broadcast');
        }

        return new Response($this->views->make('admin.broadcasts.send', [
            'broadcast' => $broadcast,
            'reach' => BroadcastWords::reach($broadcast),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
