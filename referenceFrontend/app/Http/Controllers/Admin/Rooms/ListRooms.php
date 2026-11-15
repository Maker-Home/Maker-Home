<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Rooms;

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
 * `GET /admin/rooms`: the rooms events are held in (docs/design.md EVT-25, listRooms), by name and paged
 * by the API's cursor, as a table that stacks on a phone. A retired room is on no page, as the API
 * answers. New, Rename and Retire are offered only to a person the API says may manage rooms.
 */
final readonly class ListRooms
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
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
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $rooms = $this->api->listRooms($cursor);
        if ($rooms instanceof Refusal) {
            return $this->pages->refusedPage($rooms, 'listRooms', 'Rooms');
        }

        return new Response($this->views->make('admin.rooms.index', [
            'rooms' => $rooms,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::EventsRoomManage),
        ])->render());
    }
}
