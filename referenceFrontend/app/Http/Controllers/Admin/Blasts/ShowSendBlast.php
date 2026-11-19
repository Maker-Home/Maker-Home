<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/blasts/{blastId}/send`: the window that sends a blast (docs/design.md MSG-4, MSG-5, MSG-7,
 * API-10), read fresh from `readBlast` each time it opens, since a blast is the one thing that can write
 * to every member at once. Before anything is sent it says how many each channel reaches now, from the
 * server's counts alone ({@see BlastWords::reach()}), or that they could not be counted, and asks when:
 * Now or At a set time, with the date and time in the organization's time. Its press is Send now or
 * Schedule, as When is chosen. The blast's page opens it in a modal, and it is a page of its own with
 * script off.
 */
final readonly class ShowSendBlast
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
     * @param  string  $blastId  The blast's id, from the path.
     */
    public function __invoke(string $blastId): Response
    {
        $blast = $this->api->readBlast($blastId);
        if ($blast instanceof Refusal) {
            return $this->pages->refusedPage($blast, 'readBlast', 'Send the blast');
        }

        return new Response($this->views->make('admin.blasts.send', [
            'blast' => $blast,
            'reach' => BlastWords::reach($blast),
        ])->render());
    }
}
