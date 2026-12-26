<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ChatAccounts;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Http\Requests\ChatAccounts\SetPersonChatAccountRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\Notifications\MessageTransports;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Set a person's account at a chat transport by hand (SLK-2), where the transport found none by matching
 * their email address. It takes the place of any account tied at that transport before, and clears a mark
 * that the account was untied from them by hand. An account another person holds is refused, without
 * saying who, and so is a transport that is off after it was on. The transport the path names is a plugin
 * that carries chat; one that does not is not found. It takes the person's tag, since their record lists
 * the account among the ways to reach them, and answers the person, whose ways to reach them show the
 * account as the transport holds it now: a match the call was not let replace stands, so its account can
 * differ from the one sent. Setting the account set already answers the person again, and changes nothing.
 */
final readonly class SetPersonChatAccount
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
     * Set it.
     *
     * @param  SetPersonChatAccountRequest  $request  The account.
     * @param  PersonRecord  $personId  The person the path named.
     * @param  InstalledPlugin  $pluginId  The transport the path named.
     * @return Person|Refusal The person with the account set, or a refusal with code `notFound` for a plugin that is not a chat transport;
     *                        `chatAccountTaken` for an account another person holds there;
     *                        `chatTransportOff` for a transport that takes no new tie.
     */
    public function __invoke(SetPersonChatAccountRequest $request, PersonRecord $personId, InstalledPlugin $pluginId): Person|Refusal
    {
        // A plugin that carries no chat is no transport to tie to, and is answered as a plugin of none.
        if ($pluginId->recordId === null || ! MessageTransports::carries($pluginId, Channel::ChatDirectMessage)) {
            return StandardRefusals::notFound();
        }
        $tied = $this->chatAccounts->link($personId, $pluginId, $request->account(), LinkedBy::Hand);
        if ($tied instanceof Refusal) {
            return $tied;
        }

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
