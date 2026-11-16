<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Rooms;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/rooms/{roomId}`: retire a room (docs/design.md EVT-25, retireRoom), sent from the "are
 * you sure" box of its row, and go back to the list, which no longer shows it. The events that name the
 * room keep its name, and it is offered to no new event, as the API keeps it. A refusal is shown at the
 * top of the list in the API's words.
 */
final readonly class RetireRoom
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $roomId  The room's id, from the path.
     */
    public function __invoke(Request $request, string $roomId): RedirectResponse
    {
        $retired = $this->api->retireRoom($roomId);
        if ($retired instanceof Refusal) {
            return $this->answers->actionRefused($retired, 'retireRoom', ['roomId' => $roomId], $request);
        }

        return $this->answers->done($this->urls->route('admin.rooms.index'), 'The room was deleted. Events that name it keep its name.');
    }
}
