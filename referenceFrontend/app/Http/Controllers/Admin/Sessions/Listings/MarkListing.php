<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\ApiClient;
use App\ApiClient\MarkSessionListingPostedRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SessionListing;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/sessions/{sessionId}/listings/{publisherId}/posting`: the save of the form that marks a listing
 * posted by hand ({@see ShowMarkListing}; markSessionListingPosted, docs/design.md EVT-38), with the
 * listing's address at the place where one was typed. The session's page then says what was marked, and its
 * card "Posted to" is redrawn; a refusal goes back to the form in the server's words, what was typed kept.
 * The operation is a PUT that writes once, so it takes no idempotency key: a second press marks nothing
 * twice. The form carries the session's version tag as the form read it, a listing being a part of its session,
 * and sends it back as it came ({@see RecordTags}); the server answers the session, whose listing names the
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
     * @param  UrlGenerator  $urls  The session's page and the form's.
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
     * @param  string  $sessionId  The session.
     * @param  string  $publisherId  The place.
     */
    public function __invoke(Request $request, string $sessionId, string $publisherId): RedirectResponse
    {
        $at = ['sessionId' => $sessionId, 'publisherId' => $publisherId];
        $form = $this->urls->route('admin.sessions.listings.mark', [...$at, ...ChangeProgram::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'markSessionListingPosted', self::FORM, $form);
        }
        $url = FormInput::filled($request, 'url');
        $marked = $this->api->markSessionListingPosted($sessionId, $publisherId, new MarkSessionListingPostedRequest($url === null ? Omitted::Field : trim($url)), $etag);
        if ($marked instanceof Refusal) {
            return $this->outcome->refused($request, $marked, 'markSessionListingPosted', self::FORM, $form);
        }
        $listing = array_values(array_filter($marked->listings ?? [], static fn (SessionListing $listing): bool => $listing->publisher->id === $publisherId))[0] ?? null;
        $page = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]);

        return $this->outcome->shown($request, $page, ShowSession::LISTING_MARKS);
    }
}
