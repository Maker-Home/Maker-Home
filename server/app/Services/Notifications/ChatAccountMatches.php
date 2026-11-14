<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TiedBy;
use App\Enums\People\ContactPointKind;
use App\Enums\SettingType;
use App\Models\Notifications\ChatAccount;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Finds people's chat accounts by their email address (docs/design.md SLK-2, D149, R78, R103): the
 * caller of the ability a message transport declares to find an account by an email address.
 *
 * The address asked about is one known to be the person's ({@see Destinations::knownEmail()}), so an
 * address somebody typed and nobody confirmed ties nobody's account. What a transport finds is tied as a
 * match, under the rule that a chat account belongs to one person: an account another person holds is
 * not tied, and the log does not say who holds it. A tie made by hand or by an import is never asked
 * about and never replaced; an id the import brings wins over a match, since the import ties over one. A
 * person who signs in here is matched like anyone else.
 *
 * A person is asked about when they gain or change a sign-in address, where a match tied before is
 * replaced by what the new address finds, and once a day for people with an address known to be theirs
 * and no account at a transport: a bounded number of them each run, the setting
 * {@see PER_RUN_SETTING}, the newest first and in turn from where the last run stopped, so the people
 * added most recently are asked about first and over the days everyone is. Where that is kept is working state in the cache, and losing it only starts the turn again. A
 * transport that cannot be asked now is asked nothing more in that run.
 */
final readonly class ChatAccountMatches
{
    /** The setting: how many people one daily run asks about, at most, across every transport. */
    public const string PER_RUN_SETTING = 'chatAccountMatchesPerRun';

    /** The setting's default. */
    public const int DEFAULT_PER_RUN = 200;

    /** The front of the cache's key for where the daily run stopped at a transport, before its record. */
    private const string BEFORE = 'notifications.chatAccountMatches.before.';

    /** How long where a run stopped is kept, in seconds: beyond the day between runs. */
    private const int BEFORE_KEPT_SECONDS = 604_800;

    /**
     * @param  ProviderRegistry  $registry  The transports.
     * @param  ChatAccountService  $accounts  Ties an account found.
     * @param  Destinations  $destinations  The address known to be a person's.
     * @param  SettingsReader  $settings  How many people a run asks about.
     * @param  Repository  $cache  Where the daily run stopped.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private ChatAccountService $accounts,
        private Destinations $destinations,
        private SettingsReader $settings,
        private Repository $cache,
        private LoggerInterface $log,
    ) {}

    /**
     * The setting this declares.
     */
    public static function declaration(): SettingDeclaration
    {
        return new SettingDeclaration(self::PER_RUN_SETTING, SettingType::Integer, self::DEFAULT_PER_RUN);
    }

    /**
     * Ask each transport that finds accounts for the person's account at the address known to be theirs,
     * as when they have gained or changed a sign-in address: tie it where they have none there, and in
     * place of a match tied before. A tie by hand or by an import is kept.
     *
     * @param  Person  $person  The person.
     * @return int How many accounts were tied.
     */
    public function matchPerson(Person $person): int
    {
        $email = $this->destinations->knownEmail($person);
        if ($email === null) {
            return 0;
        }
        $tied = 0;
        foreach ($this->finders() as [$provider, $transport]) {
            $held = $this->accounts->at($person, (int) $provider->recordId);
            if ($held !== null && $held->tied_by !== TiedBy::Match) {
                continue;
            }
            $tied += $this->ask($provider, $transport, $person, $email, $held) === true ? 1 : 0;
        }

        return $tied;
    }

    /**
     * The daily run: ask about people with an address known to be theirs and no account at a transport
     * that finds accounts, up to the setting's number across every transport, the newest first and in turn
     * from where the last run stopped.
     *
     * @return int How many people were asked about.
     */
    public function matchSome(): int
    {
        $budget = $this->settings->integer(self::PER_RUN_SETTING);
        $asked = 0;
        foreach ($this->finders() as [$provider, $transport]) {
            $room = $budget - $asked;
            if ($room < 1) {
                break;
            }
            $recordId = (int) $provider->recordId;
            $before = $this->cache->get(self::BEFORE.$recordId);
            $before = is_int($before) ? $before : null;
            $candidates = $this->candidates($recordId, $before, $room);
            $stopped = false;
            foreach ($candidates as $person) {
                $email = $this->destinations->knownEmail($person);
                if ($email !== null && $this->ask($provider, $transport, $person, $email, null) === null) {
                    $stopped = true;

                    break;
                }
                $asked++;
                $before = $person->id;
            }
            if (! $stopped && count($candidates) < $room) {
                // Fewer were left than there was room for: the turn is done, and the next starts again.
                $this->cache->forget(self::BEFORE.$recordId);
            } elseif ($before !== null) {
                $this->cache->put(self::BEFORE.$recordId, $before, self::BEFORE_KEPT_SECONDS);
            }
        }

        return $asked;
    }

    /**
     * The transports in use that carry chat and declare that they find an account by an email address,
     * each guarded.
     *
     * @return list<array{0: InstalledProvider, 1: MessageTransport}>
     */
    private function finders(): array
    {
        $finders = [];
        foreach ($this->registry->ofCapability(Capability::MessageTransport) as $provider) {
            if ($provider->recordId === null || ! $provider->can(MessageTransportAbility::FindsAccountByEmail) || ! MessageTransports::carries($provider, Channel::ChatDirectMessage)) {
                continue;
            }
            $transport = $this->registry->messageTransport($provider);
            if ($transport instanceof MessageTransport) {
                $finders[] = [$provider, $transport];
            }
        }

        return $finders;
    }

    /**
     * The people who stand, have an email address known to be theirs and have no account at a transport,
     * the newest first, from before the last person asked about.
     *
     * @param  int  $providerRecordId  The transport's row key.
     * @param  ?int  $before  The row key of the last person asked about in this turn; null to start one.
     * @param  int  $limit  How many at most.
     * @return list<Person>
     */
    private function candidates(int $providerRecordId, ?int $before, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $known = ContactPoint::query()->select('person_id')->where('kind', ContactPointKind::Email->value)
            ->where(static fn (Builder $point): Builder => $point->where('for_sign_in', true)->orWhereNotNull('confirmed_at'));
        $tied = ChatAccount::query()->select('person_id')->where('provider_id', $providerRecordId);

        return array_values(Person::query()->whereNull('merged_into_person_id')->when($before !== null, static fn (Builder $people): Builder => $people->where('id', '<', $before))
            ->whereIn('id', $known)->whereNotIn('id', $tied)->orderByDesc('id')->limit($limit)->get()->all());
    }

    /**
     * Ask one transport for the account at an address and tie what it finds as a match.
     *
     * @param  InstalledProvider  $provider  The transport.
     * @param  MessageTransport  $transport  The transport, guarded.
     * @param  Person  $person  The person.
     * @param  string  $email  The address known to be theirs.
     * @param  ?ChatAccount  $held  The match tied there before, which what is found replaces.
     * @return ?bool True when an account was tied; false when none was found, it was tied already, or
     *               another person holds it; null when the transport cannot be asked now.
     */
    private function ask(InstalledProvider $provider, MessageTransport $transport, Person $person, string $email, ?ChatAccount $held): ?bool
    {
        $context = ['provider' => $provider->name(), 'personId' => $person->public_id];
        $found = $transport->accountFor($email);
        if ($found instanceof Refusal) {
            $this->log->warning('A chat transport could not be asked for an account now', [...$context, 'code' => $found->code->value]);

            return null;
        }
        if ($found === null || $held?->account === $found) {
            return false;
        }
        try {
            $tied = $this->accounts->tie($person, $provider, $found, TiedBy::Match);
        } catch (RecordGone) {
            return false;
        }
        if ($tied instanceof Refusal) {
            if ($tied->code === RefusalCode::ChatAccountTaken) {
                $this->log->info('The chat account found by email is held by another person, so it is not tied', $context);
            }

            return false;
        }
        $this->log->info('A chat account was found by email and tied as a match', $context);

        return true;
    }
}
