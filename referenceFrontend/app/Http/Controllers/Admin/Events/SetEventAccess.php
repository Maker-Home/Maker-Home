<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Events\EventAccessFields;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/events/{eventId}/access`: set what a registration for an event lets its holder into
 * (setEventAccess, docs/design.md EVT-34), sent whole as the form drew it ({@see EventAccessFields}), the
 * window typed in minutes and sent in seconds. A window that is not a whole number of minutes from 0 to
 * 120 is refused on its field before anything is sent. Saved, the event's page says so, and its Access card
 * is drawn again in place; refused, the form is drawn again with the server's words, `unknownReference`
 * for a place the admin may not name among them, and what was sent. It goes with the event's version tag the
 * form was drawn with ({@see RecordTags}).
 */
final readonly class SetEventAccess
{
    /** The form's name on its page. */
    public const string FORM = 'eventAccess';

    /** What the event's page says once it is saved. */
    public const string DONE = 'The access was saved.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The event's page and the form's.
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
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $form = $this->urls->route('admin.events.access', ['eventId' => $eventId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setEventAccess', self::FORM, $form);
        }
        $read = EventAccessFields::read($request, '');
        $set = $read instanceof Refusal ? $read : $this->api->setEventAccess($eventId, EventAccessFields::toSet($read), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setEventAccess', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.events.show', ['eventId' => $eventId]), self::DONE);
    }
}
