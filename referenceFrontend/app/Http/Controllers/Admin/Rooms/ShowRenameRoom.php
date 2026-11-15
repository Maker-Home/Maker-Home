<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Rooms;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/rooms/{roomId}/rename`: the form that renames a room (docs/design.md EVT-25), with the name
 * it has now, as the API's list answers it ({@see RoomOnList}). The list opens it in a modal, and it is a
 * page of its own with script off. A room on no page of the list is the not-found page.
 */
final readonly class ShowRenameRoom
{
    /**
     * @param  RoomOnList  $rooms  Finds the room.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RoomOnList $rooms,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $roomId  The room's id, from the path.
     *
     * @throws NotFoundHttpException When no page of the list holds the room.
     */
    public function __invoke(string $roomId): Response
    {
        $room = $this->rooms->find($roomId);
        if ($room instanceof Refusal) {
            return $this->pages->refusedPage($room, 'listRooms', 'Rename the room');
        }
        if ($room === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.rooms.rename', ['room' => $room])->render());
    }
}
