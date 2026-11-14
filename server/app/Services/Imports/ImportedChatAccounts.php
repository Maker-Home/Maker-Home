<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\TiedBy;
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
 * A chat account belongs to one person: an account another person here holds is not tied, and the
 * record is listed with that difference. An account at the transport that was tied by hand or by a match
 * is this system's to keep, so one the source names in its place is listed the same way and nothing
 * changes; one the import tied before is replaced by the one the source names now.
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
     * Tie a person to the account the source names for them, inside the caller's transaction.
     *
     * @param  Person  $person  The person, placed.
     * @param  InstalledProvider  $transport  The chat transport.
     * @param  string  $account  The transport's id for the account, as the source gives it.
     * @return bool|string Whether anything was written; or what differs, for the list of the run, when
     *                     nothing is tied.
     */
    public function tie(Person $person, InstalledProvider $transport, string $account): bool|string
    {
        foreach ($this->accounts->of($person) as $tied) {
            if ($tied->provider_id !== $transport->recordId) {
                continue;
            }
            if ($tied->account === $account) {
                return false;
            }
            if ($tied->tied_by !== TiedBy::Import) {
                return 'Its chat account differs from the one tied to this person here, which is kept.';
            }
        }
        $answer = $this->accounts->tie($person, $transport, $account, TiedBy::Import);
        if ($answer instanceof Refusal) {
            return match ($answer->code) {
                RefusalCode::ChatAccountTaken => 'Its chat account is tied to another person here, so it is not tied to this one.',
                RefusalCode::Unavailable => 'Its chat account is not tied: the chat transport named for this source\'s chat accounts is being wound down.',
                default => 'Its chat account is not tied: the provider named for this source\'s chat accounts is not a chat transport.',
            };
        }

        return true;
    }
}
