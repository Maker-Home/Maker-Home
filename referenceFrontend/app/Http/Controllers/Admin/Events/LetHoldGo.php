<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/holds/{purchaseId}/cancellation`: an admin who manages registrations lets
 * a hold of seats go (docs/design.md EVT-6, SEC-13, `cancelEventPurchase`), so its seats are free at once.
 * A second press is answered as the first. A refusal, a payment going through among them, comes back to
 * the event's page in the server's words, beside the card.
 */
final readonly class LetHoldGo
{
    /** The form's name on the event's page, as its refusal names it. */
    public const string FORM = 'letHoldGo';

    /** What the page says once the hold is let go. */
    public const string DONE = 'The hold is released, and its seats are free.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let it go.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);
        $canceled = $this->api->cancelEventPurchase($eventId, $purchaseId);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelEventPurchase', self::FORM, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowEvent::HOLDS);
    }
}
