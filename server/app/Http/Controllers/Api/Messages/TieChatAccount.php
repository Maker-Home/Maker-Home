<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\TiedBy;
use App\Http\Requests\Messages\TieChatAccountRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Tie a person to their account at a chat transport by hand (docs/design.md SLK-2, D149), where the
 * transport found none by matching their email address. It takes the place of any account tied at that
 * transport before, and clears a mark that the account was untied from them by hand. An account another
 * person holds is refused, without saying who (R78), and so is a transport that is off after it was on
 * (R212). The plugin the body names is the message transport, asked as a record of the path is; one that
 * does not carry chat is not found. It answers the person as reading them does.
 */
final readonly class TieChatAccount
{
    /**
     * @param  ChatAccounts  $chatAccounts  The chat accounts.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  RecordPermissions  $records  Asks of the transport what a record of the path is asked.
     */
    public function __construct(
        private ChatAccounts $chatAccounts,
        private PersonViews $views,
        private RecordPermissions $records,
    ) {}

    /**
     * Tie it.
     *
     * @param  TieChatAccountRequest  $request  The transport and the account.
     * @param  PersonRecord  $personId  The person the path named.
     * @return Person|Refusal A refusal with code `notFound` for a plugin that is not a chat transport;
     *                        `chatAccountTaken` for an account another person holds there;
     *                        `chatTransportOff` for a transport that takes no new tie.
     */
    public function __invoke(TieChatAccountRequest $request, PersonRecord $personId): Person|Refusal
    {
        $plugin = $this->records->fromBody($request, 'pluginId', $request->pluginId());
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        if (! $plugin instanceof InstalledPlugin) {
            return StandardRefusals::notFound();
        }
        $tied = $this->chatAccounts->tie($personId, $plugin, $request->account(), TiedBy::Hand);
        if ($tied instanceof Refusal) {
            return $tied;
        }

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
