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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/chatAccounts`: tie a person to their account at a chat transport by hand,
 * where the system found none by their email address (docs/design.md SLK-2), by `tieChatAccount`, with
 * the transport chosen and the transport's own id for the account. An account another person holds is
 * refused, in the API's words.
 */
final readonly class TieChatAccount
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `providerId` and `account`.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->pages->person($personId);
        $providerId = FormInput::filled($request, 'providerId');
        $tied = $providerId === null
            ? new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what was entered needs another look.', 'The form sent no transport.', ['providerId' => 'Choose the chat transport.'], null))
            : $this->api->tieChatAccount($personId, $providerId, new TieChatAccountRequest(FormInput::text($request, 'account')));
        if ($tied instanceof Refusal) {
            return $this->outcome->refused($request, $tied, 'tieChatAccount', 'chatAccount', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The chat account was tied to the person.');
    }
}
