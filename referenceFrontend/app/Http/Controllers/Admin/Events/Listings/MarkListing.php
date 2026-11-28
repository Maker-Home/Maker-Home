<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\Listings;

use App\ApiClient\ApiClient;
use App\ApiClient\EventListing;
use App\ApiClient\EventListingDue;
use App\ApiClient\MarkEventListingPostedRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Events\ListingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/events/{eventId}/listings/{publisherId}/posting`: the save of the form that marks a listing
 * posted by hand ({@see ShowMarkListing}; markEventListingPosted, docs/design.md EVT-38), with the
 * listing's address at the place where one was typed. The event's page then says what was marked, and its
 * card "Posted to" is redrawn; a refusal goes back to the form in the server's words, what was typed kept.
 * The operation is a PUT that writes once, so it takes no idempotency key: a second press marks nothing
 * twice. The form carries the event's version tag as the form read it, a listing being a part of its event,
 * and sends it back as it came ({@see RecordTags}); the server answers the event, whose listing names the
 * place.
 */
final readonly class MarkListing
{
    /** The form's name on its page. */
    public const string FORM = 'markListing';

    /** The field the form carries what was due in, for the words of what was done. */
    public const string DUE = 'due';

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
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event.
     * @param  string  $publisherId  The place.
     */
    public function __invoke(Request $request, string $eventId, string $publisherId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'publisherId' => $publisherId];
        $form = $this->urls->route('admin.events.listings.mark', [...$at, ...ChangeCourse::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'markEventListingPosted', self::FORM, $form);
        }
        $address = FormInput::filled($request, 'address');
        $marked = $this->api->markEventListingPosted($eventId, $publisherId, new MarkEventListingPostedRequest($address === null ? Omitted::Field : trim($address)), $etag);
        if ($marked instanceof Refusal) {
            return $this->outcome->refused($request, $marked, 'markEventListingPosted', self::FORM, $form);
        }
        $listing = array_values(array_filter($marked->listings ?? [], static fn (EventListing $listing): bool => $listing->publisher->id === $publisherId))[0] ?? null;
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);

        return $this->outcome->done($request, $page, $listing === null ? 'Saved.' : ListingWords::marked(EventListingDue::tryFrom(FormInput::text($request, self::DUE)), $listing->publisher->name));
    }
}
