<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\TiedBy;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Ties a person the import places to the chat account their source record names (docs/design.md SLK-2,
 * MIG-2, D193), through the notifications part, as a tie made by an import. The account is tied only at
 * the chat transport the setting names for the source ({@see ImportSettings::CHAT_TRANSPORT}); for a
 * source it names none, nothing is tied, and the comparison shows the accounts left untied.
 *
 * A chat account belongs to one person: an account another person here holds by hand or by an import
 * is not tied, and the record is listed with that difference; one another person holds only by a match
 * is taken from them for this person, since an id the import brings wins over a match (R243). The
 * person's own account at the transport that was tied by hand is this system's to keep, so one the source
 * names in its place is listed the same way and nothing changes; one the import or a match tied before
 * is replaced by the one the source names now. The account the import tied is kept on the link of the
 * person's record, so one an admin untied by hand is not tied again from
 * the same record: it is listed as a difference, and another account the source names later is tied.
 */
final readonly class ImportedChatAccounts
{
    /**
     * @param  ChatAccounts  $accounts  Ties accounts.
     * @param  SettingsReader  $settings  Which transport each source's accounts are at.
     * @param  ProviderRegistry  $registry  Finds that transport.
     */
    public function __construct(
        private ChatAccounts $accounts,
        private SettingsReader $settings,
        private ProviderRegistry $registry,
    ) {}

    /**
     * The chat transport a source's people's accounts are at, where the setting names one that is
     * installed.
     *
     * @param  string  $sourceName  The source's name, which the setting is kept under.
     */
    public function transportFor(string $sourceName): ?InstalledProvider
    {
        $named = $this->settings->structured(ImportSettings::CHAT_TRANSPORT)[$sourceName] ?? null;

        return is_string($named) ? $this->registry->find($named) : null;
    }

    /**
     * Tie a person to the account the source names for them, inside the caller's transaction. It ties over
     * one the import tied before or a match found by email; one tied by hand is kept.
     *
     * @param  Person  $person  The person, placed.
     * @param  InstalledProvider  $transport  The chat transport.
     * @param  string  $account  The transport's id for the account, as the source gives it.
     * @param  ImportLink  $link  The link of the person's record, which keeps the account the import last tied.
     * @return bool|string Whether anything was written; or what differs, for the list of the run, when
     *                     nothing is tied.
     */
    public function tie(Person $person, InstalledProvider $transport, string $account, ImportLink $link): bool|string
    {
        $here = null;
        foreach ($this->accounts->of($person) as $tied) {
            if ($tied->provider_id === $transport->recordId) {
                $here = $tied;
            }
        }
        if ($here !== null && $here->account === $account) {
            // Kept on the link for a tie made before the link kept it; the person's tie is unchanged.
            $this->remember($link, $account);

            return false;
        }
        if ($here !== null && $here->tied_by !== TiedBy::Import && $here->tied_by !== TiedBy::Match) {
            return 'Its chat account differs from the one tied to this person here, which is kept.';
        }
        if ($here === null && $link->tied_chat_account === $account) {
            return 'Its chat account was untied from this person here after the import tied it, so it is not tied again; another account the source names would be.';
        }
        $answer = $this->accounts->tie($person, $transport, $account, TiedBy::Import);
        if ($answer instanceof Refusal) {
            return match ($answer->code) {
                RefusalCode::ChatAccountTaken => 'Its chat account is tied to another person here, so it is not tied to this one.',
                RefusalCode::ChatTransportWindingDown => 'Its chat account is not tied: the chat transport named for this source\'s chat accounts is being wound down, or is off after it was in use.',
                default => 'Its chat account is not tied: the provider named for this source\'s chat accounts is not a chat transport.',
            };
        }
        $this->remember($link, $account);

        return true;
    }

    /**
     * Keep on the link the account the import tied, and say whether that was written.
     *
     * @param  ImportLink  $link  The link of the person's record.
     * @param  string  $account  The account tied.
     */
    private function remember(ImportLink $link, string $account): bool
    {
        if ($link->tied_chat_account === $account) {
            return false;
        }
        $link->tied_chat_account = $account;
        $link->save();

        return true;
    }
}
