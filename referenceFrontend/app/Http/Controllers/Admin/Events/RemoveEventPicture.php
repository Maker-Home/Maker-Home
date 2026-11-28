<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/events/{eventId}/picture`: remove a canceled event's picture (removeEventPicture,
 * docs/design.md EVT-42), from the "are you sure" box beside the picture on the event's page. A canceled
 * event's fields are all closed, its picture's among them, where the page's Save removes the picture of any
 * other event, and its picture can still be removed, though no longer set. Back to the event's page, which says so, or draws the refusal beside the
 * box in the server's words. It goes with the event's version tag the box was drawn with ({@see RecordTags}).
 */
final readonly class RemoveEventPicture
{
    /** The box's name on the event's page, as its refusal names it. */
    public const string FORM = 'removeEventPicture';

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
     * Remove it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeEventPicture', self::FORM, $page);
        }
        $removed = $this->api->removeEventPicture($eventId, $etag);
        // A press sent again after its answer was lost finds no picture: it was removed, so the press is done.
        if ($removed instanceof Refusal && $removed->error->code !== RefusalCode::NotFound->value) {
            return $this->outcome->refused($request, $removed, 'removeEventPicture', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The picture was removed.');
    }
}
