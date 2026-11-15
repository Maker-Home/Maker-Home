<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/publication`: publish an event, so it is on the calendar for everyone it
 * is for (publishEvent, docs/design.md W-39 step 7; decision 16 of the events plan). An event that lacks
 * what publishing needs is refused with what it lacks, which its page then lists in the server's words.
 * A published event is never taken back. The box carries an idempotency key, so a second press publishes
 * once.
 */
final readonly class PublishEvent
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
     * Publish it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $published = $this->api->publishEvent($eventId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishEvent', ShowEvent::PUBLISH_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The event was published. It is on the calendar now.');
    }
}
