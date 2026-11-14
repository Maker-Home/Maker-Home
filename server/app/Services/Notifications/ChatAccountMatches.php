<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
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
 * Finds people's chat accounts by their email address (docs/design.md SLK-2, D149, R78, R103, R206,
 * R242): the caller of the ability a message transport declares to find an account by an email address.
 *
 * The address asked about is the person's match address: their sign-in address, or, for a person whose
 * details an import source is in charge of, the address the import brought. An address a person typed
 * and confirmed by a link counts for notices only, and nothing is matched by it. Before a tie the people
 * known by that address are counted: the person who signs in with it is the only one an account found by
 * it is tied to, and where nobody signs in with it, the one person known by it; where two or more are
 * known by it and none signs in with it, nobody is tied, and the log says so without naming them. What
 * a transport finds is tied as a match by {@see ChatAccountService}, which decides what a match may
 * replace; an account an admin untied from the person by hand is never tied to them again by a match.
 *
 * A person is asked about when they gain or change a sign-in address, where a match tied before is
 * replaced by what the new address finds, and where the change undoes an earlier one their match is
 * untied first, since it may be the account of whoever made that change. A transport that cannot be asked
 * then is reported, so the hook's job is tried again. And people with a match address and no account at
 * a transport are asked about by a run every ten minutes: a bounded number of them each run, the setting
 * {@see PER_RUN_SETTING}, the newest first and in turn from where the last run stopped, so the people
 * added most recently are asked about first and over the runs everyone is. The number is kept well under
 * the rate a chat service documents for its lookup by email, some fifty a minute, with room left
 * for the lookups a sign-in address change makes in the same minute, and what a run does not reach is
 * carried to the next. Where a run stopped is working state in the cache, and losing it only starts the
 * turn again. A transport that cannot be asked now is asked nothing more in that run.
 */
final readonly class ChatAccountMatches
{
    /** The setting: how many people one run asks about, at most, across every transport. */
    public const string PER_RUN_SETTING = 'chatAccountMatchesPerRun';

    /** The setting's default: half of the fifty lookups a minute a chat service documents for its lookup by email. */
    public const int DEFAULT_PER_RUN = 25;

    /** How many people one run reads for every one it may ask about, at most, skipping those with no match address. */
    private const int READ_PER_ASKED = 10;

    /** The front of the cache's key for where the run stopped at a transport, before its record. */
    private const string BEFORE = 'notifications.chatAccountMatches.before.';

    /** How long where a run stopped is kept, in seconds: well beyond the time between runs. */
    private const int BEFORE_KEPT_SECONDS = 604_800;

    /**
     * @param  ProviderRegistry  $registry  The transports.
     * @param  ChatAccountService  $accounts  Ties an account found.
     * @param  PersonRecords  $people  A person's contact points.
     * @param  ContactDetailsCharge  $charge  Whether an import source is in charge of a person's details.
     * @param  SettingsReader  $settings  How many people a run asks about.
     * @param  Repository  $cache  Where the run stopped.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private ChatAccountService $accounts,
        private PersonRecords $people,
        private ContactDetailsCharge $charge,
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
     * The address a person is matched by: their sign-in address, or the address the import brought for a
     * person an import source is in charge of; null for one with neither (R242).
     *
     * @param  Person  $person  The person.
     */
    public function matchAddress(Person $person): ?string
    {
        $points = array_values(array_filter($this->people->contactPoints($person), static fn (ContactPoint $point): bool => $point->kind === ContactPointKind::Email));
        foreach ($points as $point) {
            if ($point->for_sign_in) {
                return $point->value;
            }
        }
        if ($points === [] || ! $this->charge->isInChargeElsewhere($person)) {
            return null;
        }
        usort($points, static fn (ContactPoint $first, ContactPoint $second): int => [! $first->for_messages, $first->id] <=> [! $second->for_messages, $second->id]);

        return $points[0]->value;
    }

    /**
     * Ask each transport that finds accounts for the person's account at their match address, as when
     * they have gained or changed a sign-in address: tie it where they have none there, and in place of a
     * match tied before. A tie by hand or by an import is kept.
     *
     * @param  Person  $person  The person.
     * @return ?int How many accounts were tied; null when a transport could not be asked now, the others
     *              having been asked.
     */
    public function matchPerson(Person $person): ?int
    {
        $email = $this->matchAddress($person);
        if ($email === null) {
            return 0;
        }
        $tied = 0;
        $unasked = false;
        foreach ($this->finders() as [$provider, $transport]) {
            $held = $this->accounts->at($person, (int) $provider->recordId);
            if ($held !== null && $held->tied_by !== TiedBy::Match) {
                continue;
            }
            $asked = $this->ask($provider, $transport, $person, $email, $held);
            $unasked = $unasked || $asked === null;
            $tied += $asked === true ? 1 : 0;
        }

        return $unasked ? null : $tied;
    }

    /**
     * Untie the person's match at every transport that finds accounts, as when the address it was found by
     * is taken back by an undo; a tie by hand or by an import stays.
     *
     * @param  Person  $person  The person.
     * @return int How many matches were untied.
     */
    public function forgetMatches(Person $person): int
    {
        $untied = 0;
        foreach ($this->finders() as [$provider]) {
            $untied += $this->accounts->untieMatch($person, (int) $provider->recordId) ? 1 : 0;
        }

        return $untied;
    }

    /**
     * The run: ask about people with a match address and no account at a transport that finds accounts,
     * up to the setting's number across every transport, the newest first and in turn from where the last
     * run stopped.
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
            $candidates = $this->candidates($recordId, $before, $room * self::READ_PER_ASKED);
            $stopped = false;
            $askedHere = 0;
            foreach ($candidates as $person) {
                if ($askedHere >= $room) {
                    $stopped = true;

                    break;
                }
                $email = $this->matchAddress($person);
                if ($email !== null) {
                    if ($this->ask($provider, $transport, $person, $email, null) === null) {
                        $stopped = true;

                        break;
                    }
                    $askedHere++;
                }
                $before = $person->id;
            }
            $asked += $askedHere;
            if (! $stopped && count($candidates) < $room * self::READ_PER_ASKED) {
                // Fewer were left than there was room to read: the turn is done, and the next starts again.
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
     * The people who stand, have an email address and have no account at a transport, the newest first,
     * from before the last person asked about. Whether one has a match address is asked of each.
     *
     * @param  int  $providerRecordId  The transport's row key.
     * @param  ?int  $before  The row key of the last person read in this turn; null to start one.
     * @param  int  $limit  How many at most.
     * @return list<Person>
     */
    private function candidates(int $providerRecordId, ?int $before, int $limit): array
    {
        $withEmail = ContactPoint::query()->select('person_id')->where('kind', ContactPointKind::Email->value);
        $tied = ChatAccount::query()->select('person_id')->where('provider_id', $providerRecordId);

        return array_values(Person::query()->whereNull('merged_into_person_id')->when($before !== null, static fn (Builder $people): Builder => $people->where('id', '<', $before))
            ->whereIn('id', $withEmail)->whereNotIn('id', $tied)->orderByDesc('id')->limit($limit)->get()->all());
    }

    /**
     * Who an account found by an address may be tied to: the person who signs in with it, or where nobody
     * does, the one person whose match address it is (R78, MEM-20).
     *
     * @param  string  $email  The address.
     * @return array{0: ?int, 1: bool} The row key of that person, null for nobody; whether they sign in with it.
     */
    private function ownerOf(string $email): array
    {
        $points = ContactPoint::query()->where('kind', ContactPointKind::Email->value)->whereRaw('lower(value) = lower(?)', [$email])
            ->whereIn('person_id', Person::query()->select('id')->whereNull('merged_into_person_id'))->orderBy('id')->get();
        $known = [];
        foreach ($points as $point) {
            if ($point->for_sign_in) {
                return [$point->person_id, true];
            }
            if (! isset($known[$point->person_id])) {
                $person = Person::query()->whereKey($point->person_id)->first();
                $address = $person === null ? null : $this->matchAddress($person);
                if ($address !== null && mb_strtolower($address) === mb_strtolower($email)) {
                    $known[$point->person_id] = true;
                }
            }
        }

        return count($known) === 1 ? [(int) array_key_first($known), false] : [null, false];
    }

    /**
     * Ask one transport for the account at an address and tie what it finds as a match.
     *
     * @param  InstalledProvider  $provider  The transport.
     * @param  MessageTransport  $transport  The transport, guarded.
     * @param  Person  $person  The person.
     * @param  string  $email  Their match address.
     * @param  ?ChatAccount  $held  The match tied there before, which what is found replaces.
     * @return ?bool True when an account was tied; false when none was found, it was tied already, it was
     *               untied from them by hand, it is not theirs alone or another person holds it; null when
     *               the transport cannot be asked now.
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
        if ($this->accounts->wasUntiedByHand($person, (int) $provider->recordId, $found)) {
            $this->log->info('The chat account found by email was untied from this person by hand, so it is not tied again', $context);

            return false;
        }
        [$owner, $signsIn] = $this->ownerOf($email);
        if ($owner !== $person->id) {
            $this->log->info($owner === null
                ? 'The chat account found by email is not tied: more than one person is known by the address and none signs in with it'
                : 'The chat account found by email is not tied: another person signs in with the address', $context);

            return false;
        }
        try {
            $tied = $this->accounts->tieMatch($person, $provider, $found, $signsIn);
        } catch (RecordGone) {
            return false;
        }
        if ($tied instanceof Refusal) {
            if ($tied->code === RefusalCode::ChatAccountTaken) {
                $this->log->info('The chat account found by email is held by another person, so it is not tied', $context);
            }

            return false;
        }
        if ($tied->account !== $found) {
            // A tie by hand or by an import made while the transport was asked is kept.
            return false;
        }
        $this->log->info('A chat account was found by email and tied as a match', $context);

        return true;
    }
}
