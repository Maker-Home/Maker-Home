<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\TieChatAccountRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/chat-accounts`: tie a person to their account at a chat transport by hand,
 * where the system found none by their email address (docs/design.md SLK-2), by `tieChatAccount`, with
 * the transport chosen and the transport's own id for the account, from Link chat account
 * ({@see ShowLinkChatAccount}), and the person's version tag the form was drawn with ({@see RecordTags}). A
 * refusal, an account another person holds among them, goes back to that form in the API's words. Linked, the browser goes to the Messages section of the person's page.
 */
final readonly class TieChatAccount
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The Messages section of the person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `pluginId` and `account`.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.chatAccounts.create', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'tieChatAccount', ShowLinkChatAccount::FORM, $backTo);
        }
        $pluginId = FormInput::filled($request, 'pluginId');
        $tied = $pluginId === null
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some of what you entered is not right.', 'The form sent no transport.', ['pluginId' => 'Choose the chat service.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->tieChatAccount($personId, new TieChatAccountRequest($pluginId, FormInput::text($request, 'account')), $etag);
        if ($tied instanceof Refusal) {
            return $this->outcome->refused($request, $tied, 'tieChatAccount', ShowLinkChatAccount::FORM, $backTo);
        }

        return $this->outcome->shown($request, $this->pages->messages($personId, OpenedFrom::keptOrSent($request)), PersonMessagesReader::CHANNELS);
    }
}
