<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Rooms;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeRoomRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/rooms/{roomId}`: rename a room (docs/design.md EVT-25, changeRoom), and go back to the
 * list. The events that name the room show its new name from then on, as the API keeps it. A refusal
 * goes back to the form with the API's words and the name as it was typed.
 */
final readonly class RenameRoom
{
    /** The form's name on its page. */
    public const string FORM = 'rename';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name`.
     * @param  string  $roomId  The room's id, from the path.
     */
    public function __invoke(Request $request, string $roomId): RedirectResponse
    {
        $renamed = $this->api->changeRoom($roomId, new ChangeRoomRequest(FormInput::text($request, 'name')));
        if ($renamed instanceof Refusal) {
            return $this->outcome->refused($request, $renamed, 'changeRoom', self::FORM, $this->urls->route('admin.rooms.rename', ['roomId' => $roomId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.rooms.index'), 'The room was renamed.');
    }
}
