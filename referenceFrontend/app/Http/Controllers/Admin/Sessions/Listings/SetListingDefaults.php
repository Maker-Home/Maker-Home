<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetSessionPublisherDefaultsRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Sessions\ListingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/sessions/posting-defaults`: the save of the posting defaults ({@see ShowListingDefaults};
 * setSessionPublisherDefaults, docs/design.md EVT-38): for each place whose ticks were changed from how the
 * form drew them, both its defaults, written whole. The list of sessions then says they were saved; a
 * refusal goes back to the form in the server's words, with the places before it saved and what was
 * ticked kept. Each call is a PUT that writes whole, so it takes no idempotency key: a second press writes
 * the same. Each place's call sends back that place's version tag as its row gave it ({@see RecordTags}).
 */
final readonly class SetListingDefaults
{
    /** The form's name on its page. */
    public const string FORM = 'listingDefaults';

    /** The field the ticks are sent under, by the place's id and the type of session. */
    public const string FIELD = 'defaults';

    /** The field the form carries the ticks as drawn under. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The list's address and the form's.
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
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $ticked = FormInput::group($request, self::FIELD);
        foreach (FormInput::group($request, self::DRAWN) as $placeId => $drawn) {
            $now = is_array($ticked[$placeId] ?? null) ? $ticked[$placeId] : [];
            $class = ($now[ListingChoices::CLASS_TYPE] ?? null) === '1';
            $general = ($now[ListingChoices::EVENT_TYPE] ?? null) === '1';
            if (is_array($drawn) && ($drawn[ListingChoices::CLASS_TYPE] ?? null) === ($class ? '1' : '0') && ($drawn[ListingChoices::EVENT_TYPE] ?? null) === ($general ? '1' : '0')) {
                continue;
            }
            $etag = RecordTags::sent($request, (string) $placeId);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'setSessionPublisherDefaults', self::FORM, $this->urls->route('admin.sessions.postingDefaults'));
            }
            $set = $this->api->setSessionPublisherDefaults((string) $placeId, new SetSessionPublisherDefaultsRequest($class, $general), $etag);
            if ($set instanceof Refusal) {
                return $this->outcome->refused($request, $set, 'setSessionPublisherDefaults', self::FORM, $this->urls->route('admin.sessions.postingDefaults'));
            }
        }

        return $this->outcome->done($request, $this->urls->route('admin.sessions.index'), ListingWords::DEFAULTS_SAVED);
    }
}
