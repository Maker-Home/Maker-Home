<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RequestSignInLinkRequest;
use App\ApiClient\RequestSignInLinkRequestType;
use App\Enums\PageReason;
use App\Services\Checkout\ChallengePages;
use App\Services\SignIn\LinkPages;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /sign-in/link-request` and `POST /sign-in/reset`: ask for a sign-in link, from the sign-in form, or
 * for a reset link, from the reset page (docs/design.md SEC-16, SEC-20), by `requestSignInLink` with the
 * address typed. The server answers the same whether or not the address is on file, so the browser goes
 * back to the form's page, which says in place of the form that a link is on its way if the address is
 * known ({@see LinkPages::sent()}). A refusal, a wait among them,
 * comes back to the form it was sent from in the server's words, with only the address put back.
 *
 * The route gives the type of link and the form's page, so one class serves both forms.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class AskForLink
{
    /** The name of the sign-in form's link region, which a refusal answers on the sign-in page. */
    public const string SIGN_IN_FORM = 'signInLink';

    /**
     * @param  ApiClient  $api  The API.
     * @param  LinkPages  $pages  Where the answer leads.
     */
    public function __construct(
        private ApiClient $api,
        private LinkPages $pages,
    ) {}

    /**
     * Ask for it.
     *
     * @param  Request  $request  The form, with the field `address`, on a route whose defaults name the
     *                            type of link (`type`) and the form's page (`backTo`).
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $type = RequestSignInLinkRequestType::from((string) $request->route('type'));
        $backTo = (string) $request->route('backTo');
        $address = $request->request->get('address');
        $address = is_string($address) ? $address : '';
        $asked = $this->api->requestSignInLink(new RequestSignInLinkRequest($address, $type, ChallengePages::answer($request)));
        if ($asked instanceof Refusal) {
            return $this->pages->refused($asked, 'requestSignInLink', $backTo, $type === RequestSignInLinkRequestType::SignIn ? self::SIGN_IN_FORM : null, $request->only(['address']));
        }

        return $this->pages->sent($backTo);
    }
}
