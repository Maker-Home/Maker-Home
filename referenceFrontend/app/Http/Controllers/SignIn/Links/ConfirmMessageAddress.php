<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\ConfirmMessageAddressFromLinkRequest;
use App\ApiClient\FrontendLinkType;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\SignIn\LinkPages;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /sign-in/confirm-message-address`: confirm the address for messages of the link this browser opened
 * (docs/design.md SEC-14, SEC-32, API-13, R96), by `confirmMessageAddressFromLink`, which names the opening
 * the form carried. Done, the browser goes back to this page, which says the address is confirmed. A link that
 * does not work comes back to this page, which says so; any other refusal, `anotherLinkOpened` among them,
 * comes back to this page in the API's words. A second press moments later is the server's to answer as the
 * first.
 *
 * The form carries the id of the opening its page was drawn for ({@see OpenedLink::FIELD}). Where that is not
 * the opening of the link open in this browser now, another link landed after the page was drawn, and nothing
 * is sent: the browser goes to the page of the link that is open, which names it (SEC-32, S-13).
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class ConfirmMessageAddress
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  LinkPages  $pages  Where the answer leads.
     */
    public function __construct(
        private ApiClient $api,
        private LinkPages $pages,
    ) {}

    /**
     * Press it.
     *
     * @param  Request  $request  The form, with the opening's id.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $open = $this->pages->opened();
        $posted = FormInput::text($request, OpenedLink::FIELD);
        if ($open === null || ! $open->is(FrontendLinkType::MessageAddress) || ! $open->isOpening($posted)) {
            return $this->pages->sentForAnotherOpening();
        }
        $pressed = $this->api->confirmMessageAddressFromLink(new ConfirmMessageAddressFromLinkRequest($posted));
        if ($pressed instanceof Refusal) {
            return $this->pages->refused($pressed, 'confirmMessageAddressFromLink', LinkPaths::CONFIRM_MESSAGE_ADDRESS);
        }

        return $this->pages->done(LinkPaths::CONFIRM_MESSAGE_ADDRESS);
    }
}
