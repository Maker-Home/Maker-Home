<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\TiedBy;
use App\Http\Requests\Messages\TieChatAccountRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Tie a person to their account at a chat transport by hand (docs/design.md SLK-2, D149), where the
 * transport found none by matching their email address. It takes the place of any account tied at that
 * transport before, and clears a mark that the account was untied from them by hand. An account another
 * person holds is refused, without saying who (R78), and so is a transport being wound down or off after
 * it was in use (R212). The provider in the path is the message transport; one that does not carry chat
 * is not found. It answers the person as reading them does.
 */
final readonly class TieChatAccount
{
    /**
     * @param  ChatAccounts  $chatAccounts  The chat accounts.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private ChatAccounts $chatAccounts,
        private PersonViews $views,
    ) {}

    /**
     * Tie it.
     *
     * @param  TieChatAccountRequest  $request  The account.
     * @param  PersonRecord  $personId  The person the path named.
     * @param  InstalledProvider  $providerId  The transport the path named.
     * @return Person|Refusal A refusal with code `notFound` for a provider that is not a chat transport;
     *                        `chatAccountTaken` for an account another person holds there;
     *                        `chatTransportWindingDown` for a transport that takes no new tie.
     */
    public function __invoke(TieChatAccountRequest $request, PersonRecord $personId, InstalledProvider $providerId): Person|Refusal
    {
        $tied = $this->chatAccounts->tie($personId, $providerId, $request->account(), TiedBy::Hand);
        if ($tied instanceof Refusal) {
            return $tied;
        }

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
