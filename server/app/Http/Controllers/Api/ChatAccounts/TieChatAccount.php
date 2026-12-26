<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ChatAccounts;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\ChatAccounts\TieChatAccountRequest;
use App\Http\Resources\ChatAccounts\ChatAccount;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\Notifications\MessageTransports;
use App\Support\Api\InputRecords;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Tie a person to their account at a chat transport by hand (SLK-2), where the transport found none by
 * matching their email address. It takes the place of any account tied at that transport before, and
 * clears a mark that the account was untied from them by hand. An account another person holds is
 * refused, without saying who, and so is a transport that is off after it was on. The plugin the body
 * names is the message transport, asked as a record of the path is; one that
 * does not carry chat is not found. It answers the account tied, as the transport holds it now: a match the
 * call was not let replace stands, so its account can differ from the one sent. Tying the account tied
 * already answers it again, and changes nothing.
 */
final readonly class TieChatAccount
{
    /**
     * @param  ChatAccounts  $chatAccounts  The chat accounts.
     */
    public function __construct(
        private ChatAccounts $chatAccounts,
    ) {}

    /**
     * Tie it.
     *
     * @param  TieChatAccountRequest  $request  The transport and the account.
     * @param  Person  $personId  The person the path named.
     * @return ChatAccount|Refusal The account tied, or a refusal with code `unknownReference` for a plugin that is not a chat transport;
     *                             `chatAccountTaken` for an account another person holds there;
     *                             `chatTransportOff` for a transport that takes no new tie.
     */
    public function __invoke(TieChatAccountRequest $request, Person $personId): ChatAccount|Refusal
    {
        $plugin = InputRecords::of($request)->one('pluginId', InstalledPlugin::class);
        // A plugin that carries no chat is no transport to tie to, and is answered as a plugin of none.
        if (! $plugin instanceof InstalledPlugin || $plugin->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatDirectMessage)) {
            return ResolveInputIds::unknown('pluginId');
        }
        $tied = $this->chatAccounts->link($personId, $plugin, $request->account(), LinkedBy::Hand);
        if ($tied instanceof Refusal) {
            return $tied;
        }

        return new ChatAccount(Reference::byId($plugin->id, $plugin->name()), $tied->chatAccount->account);
    }
}
