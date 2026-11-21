<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\ChangeAddressSubscriptionsRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `PUT /lists/addresses/{addressId}`: the presses on the page a link to manage an address's lists opens
 * (docs/design.md MSG-5, SEC-32, `changeAddressSubscriptions`), with the link's token and never a
 * signed-in person's. Save the choices sends the lists ticked, and every other list shown is left; Leave
 * every list, one press, leaves them all, a list everyone gets included. Back to the page, which says
 * what was done, or shows the API's refusal. Where this browser holds no token for the address, the page
 * says to open the link again. Each press goes with the version tag the page was drawn with
 * ({@see RecordTags}), and a change made since is refused in the server's words.
 */
final readonly class ChangeAddressSubscriptions
{
    /** The field of the lists ticked, each a list's id. */
    public const string LISTS_FIELD = 'lists';

    /** The field of the press that leaves every list: `1`. */
    public const string LEAVE_ALL_FIELD = 'leaveAll';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The sentence or the refusal for the page.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The link's page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $addressId  The address the link is for.
     */
    public function __invoke(Request $request, string $addressId): RedirectResponse
    {
        $page = new RedirectResponse($this->urls->route('lists.address', ['addressId' => $addressId], false), 303);
        $token = $this->tokens->tokenFor($addressId, SinglePurposeLinkType::ManageSubscriptions->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $page;
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            $this->feedback->refused($this->refusals->untagged('changeAddressSubscriptions'), ShowAddressSubscriptions::FORM);
            $request->flashOnly([RecordTags::FIELD]);

            return $page;
        }
        $leaveAll = FormInput::ticked($request, self::LEAVE_ALL_FIELD);
        $lists = $leaveAll ? [] : array_values(array_unique(array_filter(FormInput::values($request, self::LISTS_FIELD), static fn (string $id): bool => preg_match('/^[A-Za-z0-9]{22}$/', $id) === 1)));
        $changed = $this->links->client($token)->changeAddressSubscriptions(new ChangeAddressSubscriptionsRequest($lists, $leaveAll ? true : Omitted::Field), $etag);
        if ($changed instanceof Refusal) {
            $this->feedback->refused($this->refusals->forPerson($changed, 'changeAddressSubscriptions'), ShowAddressSubscriptions::FORM);
            $request->flashOnly([RecordTags::FIELD]);

            return $page;
        }
        $this->feedback->done($leaveAll ? $changed->address.' left every list. No list will be sent to it.' : 'Your choices were saved.');

        return $page;
    }
}
