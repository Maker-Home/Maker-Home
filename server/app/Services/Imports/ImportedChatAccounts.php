<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Notifications\LinkedBy;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Ties a person the import places to the chat account their source record names (docs/design.md SLK-2,
 * MIG-2, D193), through the notifications part, as a tie made by an import. The account is tied at the
 * chat transport the setting names for the source ({@see ImportSettings::CHAT_TRANSPORT}); where it names
 * none, at the one chat transport in use that carries chat. Where it names none and two or more such are in
 * use, or none is, nothing is tied, the comparison says so, and it shows the accounts left untied.
 *
 * What the tie may replace is the notifications part's to decide, under its locks, and this reads its
 * answer. A chat account belongs to one person: an account another person here holds by hand or by an
 * import is not tied, and the record is listed with that difference; one another person holds only by a
 * match is taken from them for this person, since an id the import brings wins over a match (R243), and
 * the record is listed so an admin looks at whether the source's id is right. The person's own account at
 * the transport that was tied by hand is this system's to keep, so one the source names in its place is
 * listed and nothing changes; one the import or a match tied before is replaced by the one the source
 * names now, and the same account held by a match becomes the import's. An account an admin untied from
 * the person by hand is not tied again by the import: it is listed as a difference, and another account
 * the source names later is tied. The account the import tied is kept on the link of the person's record.
 */
final readonly class ImportedChatAccounts
{
    /**
     * @param  ChatAccounts  $accounts  Ties accounts.
     * @param  SettingsReader  $settings  Which transport each source's accounts are at.
     * @param  PluginRegistry  $registry  Finds that transport.
     */
    public function __construct(
        private ChatAccounts $accounts,
        private SettingsReader $settings,
        private PluginRegistry $registry,
    ) {}

    /**
     * The chat transport a source's people's accounts are at: the one the setting names, where it is
     * installed; where it names none, the one plugin of chat transports in use that carries chat. Beside it,
     * where the setting names none and that is not one, how many there are, so the comparison says why none
     * was taken; null otherwise.
     *
     * @param  string  $sourceName  The source's name, which the setting is kept under.
     * @return array{0: ?InstalledPlugin, 1: ?int}
     */
    public function transportFor(string $sourceName): array
    {
        $named = $this->settings->structured(ImportSettings::CHAT_TRANSPORT)[$sourceName] ?? null;
        if (is_string($named)) {
            return [$this->registry->find($named), null];
        }
        $chat = array_values(array_filter($this->registry->ofCapability(Capability::MessageTransportInterface), static fn (InstalledPlugin $plugin): bool => $plugin->can(MessageTransportAbility::CarriesChat)));

        return count($chat) === 1 ? [$chat[0], null] : [null, count($chat)];
    }

    /**
     * Tie a person to the account the source names for them, inside the caller's transaction. It ties over
     * one the import tied before or a match found by email; one tied by hand is kept.
     *
     * @param  Person  $person  The person, placed.
     * @param  InstalledPlugin  $transport  The chat transport.
     * @param  string  $account  The transport's id for the account, as the source gives it.
     * @param  ImportLink  $link  The link of the person's record, which keeps the account the import last tied.
     * @return array{0: bool, 1: bool, 2: ?string} Whether the account the source names is tied to the
     *                                             person now; whether anything was written; what
     *                                             differs, for the list of the run, or null.
     */
    public function tie(Person $person, InstalledPlugin $transport, string $account, ImportLink $link): array
    {
        if ($transport->recordId !== null && $this->accounts->wasUnlinkedManually($person, $transport->recordId, $account)) {
            return [false, false, 'Its chat account was unlinked from this person here manually, so it is not linked again; another account the source names would be.'];
        }
        $result = $this->accounts->link($person, $transport, $account, LinkedBy::Import);
        if ($result instanceof Refusal) {
            return [false, false, match ($result->code) {
                RefusalCode::ChatAccountTaken => 'Its chat account is linked to another person here, so it is not linked to this one.',
                RefusalCode::ChatTransportOff => 'Its chat account is not linked: the chat transport named for this source\'s chat accounts is off after it was on.',
                default => 'Its chat account is not linked: the plugin named for this source\'s chat accounts is not a chat transport.',
            }];
        }
        $tied = $result->chatAccount;
        if ($tied->account !== $account) {
            return [false, false, 'Its chat account differs from the one linked to this person here, which is kept.'];
        }
        $written = $tied->wasChanged() || $tied->wasRecentlyCreated || $result->tookFromAnother;
        $written = $this->remember($link, $account) || $written;

        return [true, $written, $result->tookFromAnother
            ? 'Its chat account was linked to another person here by a match, and is now linked to this one: look at whether the source holds the right account for this record.'
            : null];
    }

    /**
     * Untie the person's matches, inside the caller's transaction, as when the import changes the address
     * they were found by: the run then asks by the new one (R242).
     *
     * @param  Person  $person  The person.
     */
    public function forgetMatches(Person $person): void
    {
        $this->accounts->unlinkMatches($person);
    }

    /**
     * Keep on the link the account the import tied, and say whether that was written.
     *
     * @param  ImportLink  $link  The link of the person's record.
     * @param  string  $account  The account tied.
     */
    private function remember(ImportLink $link, string $account): bool
    {
        if ($link->linked_chat_account === $account) {
            return false;
        }
        $link->linked_chat_account = $account;
        $link->save();

        return true;
    }
}
