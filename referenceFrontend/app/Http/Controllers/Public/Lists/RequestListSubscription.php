<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RequestListSubscriptionRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /lists/join`: Subscribe on the card a visitor joins a mailing list from (docs/design.md MSG-3,
 * SEC-14, SEC-16, `requestListSubscription`), sent once under the form's idempotency key. Nothing is added:
 * the server sends the address's owner the email that confirms. The browser goes back to the page the
 * card was pressed on, the visitor's home or the page of its own ({@see JoinCard::FROM}), where the card
 * then says only {@see JoinCard::SENT}, the same for any address; where the press acts in place
 * (public/assets/parts.js) the card alone is redrawn. A refusal is drawn under the field in the server's
 * words, with what was typed put back, which is drawn in that form and nowhere else. Where several lists
 * are open and none is chosen, the frontend says so and sends nothing.
 */
final readonly class RequestListSubscription
{
    /** What the card says where several lists are open and none was chosen. */
    public const string CHOOSE = 'Choose a list.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page with a refusal.
     * @param  AdminFeedback  $feedback  Notes for the page that the email was asked for.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Ask for the email that confirms.
     *
     * @param  Request  $request  The form: the list, the email address, the idempotency key and the page it came from.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = FormInput::text($request, JoinCard::FROM) === JoinCard::FROM_PAGE ? $this->urls->route('lists.join') : $this->urls->route('public.home');
        $listId = FormInput::text($request, JoinCard::LIST);
        if ($listId === '') {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Malformed->value, self::CHOOSE, 'The form named no mailing list.', [JoinCard::LIST => self::CHOOSE], null, null, null, null, null, null, null, null, null, null, null, null)), 'requestListSubscription', JoinCard::FORM, $backTo);
        }
        $asked = $this->api->requestListSubscription($listId, new RequestListSubscriptionRequest(trim(FormInput::text($request, JoinCard::ADDRESS))), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'requestListSubscription', JoinCard::FORM, $backTo);
        }
        $this->feedback->keep(JoinCard::PART, ['mailingListId' => $asked->mailingListId]);

        return new RedirectResponse($backTo, 303);
    }
}
