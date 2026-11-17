<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelEventRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/cancellation`: cancel an event, with the reason people will read
 * (cancelEvent, docs/design.md EVT-8; decision 17 of the events plan). It frees its area; a published
 * one stays on the calendar, marked canceled with the reason, until it is over. The box carries an
 * idempotency key, so a second press cancels once.
 */
final readonly class CancelEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The event's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The box's form, with the reason.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $canceled = $this->api->cancelEvent($eventId, new CancelEventRequest(FormInput::text($request, 'reason')), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelEvent', ShowEvent::CANCEL_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The event was canceled.');
    }
}
