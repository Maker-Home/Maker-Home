<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/events/{eventId}/payArrangement`: Use the course's, from the box on a class's page
 * (docs/design.md INS-3, clearEventPayArrangement). The class's own arrangement and its percents are
 * removed, and it follows its course again. Back to the class's page, with the API's refusal at the
 * Instructor pay card where it refuses.
 */
final readonly class ClearEventPayArrangement
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The class's page.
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
     * @param  Request  $request  The box's form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearEventPayArrangement', InstructorPayCard::CLEAR_FORM, $page);
        }
        $cleared = $this->api->clearEventPayArrangement($eventId, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearEventPayArrangement', InstructorPayCard::CLEAR_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The class uses the course\'s instructor pay.');
    }
}
