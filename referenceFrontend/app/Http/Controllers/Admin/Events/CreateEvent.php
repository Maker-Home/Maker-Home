<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events`: make an event (createEvent, docs/design.md W-39, W-54), a draft or a private one,
 * from the form as {@see EventInput} reads it, and go on to its page, where what the server filled from
 * the course or from the event it started from is shown. A refusal, an area another event holds then
 * among them, comes back to the form in the server's words. The form carries the idempotency key its page
 * drew, so a second press, or a press again after an answer whose outcome is not known, makes no second
 * event (API-4).
 */
final readonly class CreateEvent
{
    /** The form's name on its page. */
    public const string FORM = 'event';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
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
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $from = FormInput::filled($request, 'fromEventId');
        $backTo = $this->urls->route('admin.events.new', $from === null ? (FormInput::text($request, 'hold') === '1' ? ['hold' => '1'] : []) : ['from' => $from]);
        $event = (new EventInput($request, $this->time))->toCreate();
        $made = $event instanceof Refusal ? $event : $this->api->createEvent($event, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createEvent', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.events.show', ['eventId' => $made->event->id]), 'The event was created.');
    }
}
