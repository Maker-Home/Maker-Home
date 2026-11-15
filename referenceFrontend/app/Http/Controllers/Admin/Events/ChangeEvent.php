<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/events/{eventId}`: change an event's facts (changeEvent, docs/design.md W-39 step 5),
 * sending only what was typed otherwise than the form was drawn with ({@see EventInput}); a form sent
 * with nothing changed calls nothing. A refusal, a published event made private or a canceled one among
 * them, comes back to the form in the server's words.
 */
final readonly class ChangeEvent
{
    /** The form's name on its page. */
    public const string FORM = 'eventFacts';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Gives the organization's currency.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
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
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $change = (new EventInput($request, $this->time))->toChange();
        if ($change === null) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $changed = $change instanceof Refusal ? $change : $this->api->changeEvent($eventId, $change);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeEvent', self::FORM, $this->urls->route('admin.events.edit', ['eventId' => $eventId]));
        }

        return $this->outcome->done($request, $page, 'The event was changed.');
    }
}
