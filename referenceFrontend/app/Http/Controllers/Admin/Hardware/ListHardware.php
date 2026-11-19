<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/hardware`: the Hardware page (docs/design.md D38, R586, R576, INT-14): everything the
 * organization has attached or placed, by name, each with its type, its location, its status and when
 * it was last seen, its version, its screen and its demonstration. The pieces are read from `listHardware` a page at a
 * time, up to {@see MOST_PAGES} pages; the page says so where more were left unread. While the page is
 * open, public/assets/parts.js reads it again every {@see READ_AGAIN_SECONDS} seconds, through this frontend, and
 * puts the new table in place of the old. For a person who may manage hardware, each piece is set up,
 * given its screen, put in a demonstration, revoked and retired here, and a piece is added.
 */
final readonly class ListHardware
{
    /** The most pages of hardware read for one page. */
    public const int MOST_PAGES = 5;

    /** The seconds between two reads of the page while it is open. */
    public const int READ_AGAIN_SECONDS = 5;

    /** The pieces on one page of hardware read. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $access  Whether the person may manage hardware.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $access,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $hardware = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listHardware(cursor: $cursor, limit: self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return $this->answers->refusedPage($page, 'listHardware', 'Hardware');
            }
            array_push($hardware, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return new Response($this->views->make('admin.hardware.index', [
            'hardware' => $hardware,
            'more' => $cursor !== null,
            'now' => $this->clock->now(),
            'mayManage' => $this->access->holds(PermissionKey::AccessHardwareManage),
            'readAgain' => self::READ_AGAIN_SECONDS,
        ])->render());
    }
}
