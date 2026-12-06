<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RegisterPersonForEventRequest;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/registrations/{personId}`: an admin registers a person for an event, with
 * a reason, at no charge or with an invoice left for them to pay (docs/design.md ADM-1,
 * `registerPersonForEvent`). The server runs every check a person's own registering runs, and charges
 * nobody's saved method. The form carries the idempotency key its page drew, so a second press registers
 * once. Registered, the admin goes back to the event's page with the sentence; refused, back to the form
 * with the server's words and what was typed.
 */
final readonly class AddRegistration
{
    /** What the event's page says once the person is registered. */
    public const string DONE = 'The person is registered.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Register the person.
     *
     * @param  Request  $request  The form: the reason, the charge chosen and the idempotency key.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $personId): RedirectResponse
    {
        $made = $this->api->registerPersonForEvent($eventId, new RegisterPersonForEventRequest(
            $personId,
            FormInput::text($request, 'reason'),
            FormInput::text($request, 'charge') !== 'invoice',
            // The pricing level chosen where the event offers several (EVT-43); left out where it offers one.
            pricingLevelId: FormInput::filled($request, 'pricingLevelId') ?? Omitted::Field,
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'registerPersonForEvent', ShowAddRegistration::FORM, $this->urls->route('admin.events.registrations.new', ['eventId' => $eventId, 'personId' => $personId, ...ChangeCourse::listOf($request)]));
        }

        return $this->outcome->shown($request, $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]), ShowEvent::REGISTRATIONS);
    }
}
