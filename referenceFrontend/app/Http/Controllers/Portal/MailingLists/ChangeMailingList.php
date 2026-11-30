<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonSubscriptionRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/lists/{mailingListId}`: join a mailing list or leave it (docs/design.md MSG-5,
 * `changePersonSubscription`), at the email address known to be the person's, which needs no email to
 * confirm it. The form's one field says which; a choice that changes nothing writes nothing. Back to the
 * page, which says what was done, or shows the API's refusal above the lists.
 */
final readonly class ChangeMailingList
{
    /** The field that says which: `1` to join, `0` to leave. */
    public const string SUBSCRIBED_FIELD = 'subscribed';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose choice it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $mailingListId  The list.
     */
    public function __invoke(Request $request, string $mailingListId): RedirectResponse
    {
        $page = $this->urls->route('portal.lists');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowMailingLists::FORM, $page);
        }
        $subscribed = FormInput::ticked($request, self::SUBSCRIBED_FIELD);
        $changed = $this->api->changePersonSubscription($token->person->id, $mailingListId, new ChangePersonSubscriptionRequest($subscribed));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePersonSubscription', ShowMailingLists::FORM, $page);
        }

        return $this->outcome->done($request, $page, $changed->subscribed ? 'You joined '.$changed->name.'.' : 'You left '.$changed->name.'.');
    }
}
