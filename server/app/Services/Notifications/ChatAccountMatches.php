<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\NamedLock;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Enums\People\ContactPointType;
use App\Enums\SettingType;
use App\Models\Notifications\ChatAccount;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds people's chat accounts by their email address (docs/design.md SLK-2, D149, R78, R103, R206,
 * R242): the caller of the ability a message transport declares to find an account by an email address.
 *
 * The address asked about is the person's match address: their sign-in address, or, for a person whose
 * details an import source is in charge of, the address the import brought. An address a person typed
 * and confirmed by a link counts for notices only, and nothing is matched by it. Before a transport is
 * asked, the people known by that address are counted: the person who signs in with it is the only one
 * an account found by it is tied to, and where nobody signs in with it, the one person known by it;
 * where two or more are known by it and none signs in with it, nobody is tied, no call is made for them,
 * and the log says so without naming them. What a transport finds is tied as a match by
 * {@see ChatAccountService}, which decides what a match may replace; an account an admin untied from the
 * person by hand is never tied to them again by a match.
 *
 * A person is asked about when they gain or change a sign-in address; a match found by an address an
 * import brought is untied when the import changes it, and the run asks by the new one. A match is only
 * ever what the person's match address finds now: where the address
 * asked about finds the person no account of their own, because it finds none, or one that cannot be
 * tied to them, the match tied before is untied, so an account an earlier address found never outlasts
 * it. A transport that cannot be asked then is reported, so the hook's job is tried again, but only
 * where the person holds a match there that the new address may replace: a person with no account there
 * is left to the run, which asks them anyway.
 *
 * People with a match address and no account at a transport are asked about by a run every ten minutes:
 * a bounded number of calls each run, the setting {@see PER_RUN_SETTING}, under a ceiling of
 * {@see MOST_PER_RUN}, and no more than {@see MOST_RUN_SECONDS} of the run's time, the newest first and
 * in turn from where the last run stopped, so the people added most recently are asked about first and
 * over the runs everyone is. A person the account could not be tied to costs no call and moves the turn
 * on. The transports take turns at the head of the run, so a transport behind one with many people to
 * ask still gets the run's calls every other run. The number is kept under the rate a chat service
 * documents for its lookup by email, some fifty a minute, with room left for the lookups a sign-in
 * address change makes in the same minute, and what a run does not reach is carried to the next. One run
 * works at a time: a run holds a named lock for as long as it is at work, released when it ends or when
 * its process dies, and a second run that finds it held asks nothing. Where a run stopped, and which
 * transport led it, is working state in the cache, and losing it only starts the turn again. A transport
 * that cannot be asked now is asked nothing more in that run.
 */
final readonly class ChatAccountMatches
{
    /** The setting: how many people one run asks about, at most, across every transport. */
    public const string PER_RUN_SETTING = 'chatAccountMatchesPerRun';

    /** The setting's default: half of the fifty lookups a minute a chat service documents for its lookup by email. */
    public const int DEFAULT_PER_RUN = 25;

    /** The setting's ceiling: a run's calls go out together, so they stay under the fifty a minute, with room for a sign-in address change's. */
    public const int MOST_PER_RUN = 40;

    /** How long a run goes on making calls, in seconds, so a slow chat service never holds the tick for long. */
    public const int MOST_RUN_SECONDS = 60;

    /** The named lock a run holds while it is at work. */
    public const string RUN_LOCK = 'notifications.chatAccountMatches.run';

    /** The cache's key for the transport the last run began at. */
    private const string LED_BY = 'notifications.chatAccountMatches.ledBy';

    /** How many people one run reads for every one it may ask about, at most, skipping those with no match address. */
    private const int READ_PER_ASKED = 10;

    /** The front of the cache's key for where the run stopped at a transport, before its record. */
    private const string BEFORE = 'notifications.chatAccountMatches.before.';

    /** How long where a run stopped is kept, in seconds: well beyond the time between runs. */
    private const int BEFORE_KEPT_SECONDS = 604_800;

    /**
     * @param  PluginRegistry  $registry  The transports.
     * @param  ChatAccountService  $accounts  Ties an account found.
     * @param  PersonRepository  $people  A person's contact points.
     * @param  ContactDetailsOwnership  $charge  Whether an import source is in charge of a person's details.
     * @param  SettingsReader  $settings  How many people a run asks about.
     * @param  Repository  $cache  Where the run stopped.
     * @param  LoggerInterface  $log  The log.
     * @param  NamedLock  $locks  Keeps a second run out while one is at work.
     * @param  ClockInterface  $clock  How long a run has been at work.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ChatAccountService $accounts,
        private PersonRepository $people,
        private ContactDetailsOwnership $charge,
        private SettingsReader $settings,
        private Repository $cache,
        private LoggerInterface $log,
        private NamedLock $locks,
        private ClockInterface $clock,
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
        $points = array_values(array_filter($this->people->getContactPoints($person), static fn (ContactPoint $point): bool => $point->type === ContactPointType::Email));
        foreach ($points as $point) {
            if ($point->for_sign_in) {
                return $point->value;
            }
        }
        if ($points === [] || ! $this->charge->isManagedExternally($person)) {
            return null;
        }
        usort($points, static fn (ContactPoint $first, ContactPoint $second): int => [! $first->for_messages, $first->id] <=> [! $second->for_messages, $second->id]);

        return $points[0]->value;
    }

    /**
     * Ask each transport that finds accounts for the person's account at their match address, as when
     * they have gained or changed a sign-in address: tie it where they have none there, and in place of a
     * match tied before, which is untied where the address finds them no account of their own. A tie by
     * hand or by an import is kept.
     *
     * @param  Person  $person  The person.
     * @return ?int How many accounts were tied; null when a transport at which the person holds a match
     *              could not be asked now, the others having been asked.
     */
    public function matchPerson(Person $person): ?int
    {
        $email = $this->matchAddress($person);
        if ($email === null) {
            return 0;
        }
        [$owner, $signsIn] = $this->ownerOf($email);
        $tied = 0;
        $unasked = false;
        foreach ($this->finders() as [$plugin, $transport]) {
            $recordId = (int) $plugin->recordId;
            $held = $this->accounts->at($person, $recordId);
            if ($held !== null && $held->linked_by !== LinkedBy::Match) {
                continue;
            }
            if ($owner !== $person->id) {
                $this->notTheirs($plugin, $person, $owner, $held);

                continue;
            }
            $asked = $this->ask($plugin, $transport, $person, $email, $signsIn, $held);
            if ($asked === null && $held === null) {
                $this->log->info('The person holds no account at the chat transport, so the run asks about them later', ['plugin' => $plugin->name(), 'personId' => $person->public_id]);
            }
            $unasked = $unasked || ($asked === null && $held !== null);
            $tied += $asked === true ? 1 : 0;
        }

        return $unasked ? null : $tied;
    }

    /**
     * Untie the person's match at every transport that finds accounts, as when the address it was found by
     * is taken back by an undo, or put right for the person by an admin; a tie by hand or by an import stays.
     *
     * @param  Person  $person  The person.
     * @return int How many matches were untied.
     */
    public function forgetMatches(Person $person): int
    {
        $untied = 0;
        foreach ($this->finders() as [$plugin]) {
            $untied += $this->accounts->untieMatch($person, (int) $plugin->recordId) ? 1 : 0;
        }

        return $untied;
    }

    /**
     * The run: ask about people with a match address and no account at a transport that finds accounts,
     * up to the setting's number of calls across every transport and the run's time, the newest first and
     * in turn from where the last run stopped, the transport after the one the last run began at first.
     *
     * @return ?int How many people were asked about; null when another run is at work, and nobody was.
     */
    public function matchSome(): ?int
    {
        if (! $this->locks->acquireForSession(self::RUN_LOCK, 0)) {
            $this->log->info('Another run of the chat account matches is at work, so this one asks nobody');

            return null;
        }
        try {
            return $this->runTurns();
        } finally {
            $this->locks->releaseForSession(self::RUN_LOCK);
        }
    }

    /**
     * The run's work, under its lock.
     */
    private function runTurns(): int
    {
        $budget = min(self::MOST_PER_RUN, max(1, $this->settings->integer(self::PER_RUN_SETTING)));
        $ends = $this->clock->now()->getTimestamp() + self::MOST_RUN_SECONDS;
        $asked = 0;
        foreach ($this->inTurn($this->finders()) as [$plugin, $transport]) {
            $room = $budget - $asked;
            if ($room < 1 || $this->clock->now()->getTimestamp() >= $ends) {
                break;
            }
            $recordId = (int) $plugin->recordId;
            $before = $this->cache->get(self::BEFORE.$recordId);
            $before = is_int($before) ? $before : null;
            $candidates = $this->candidates($recordId, $before, $room * self::READ_PER_ASKED);
            $stopped = false;
            $askedHere = 0;
            foreach ($candidates as $person) {
                if ($askedHere >= $room || $this->clock->now()->getTimestamp() >= $ends) {
                    $stopped = true;

                    break;
                }
                $email = $this->matchAddress($person);
                if ($email !== null) {
                    [$owner, $signsIn] = $this->ownerOf($email);
                    if ($owner !== $person->id) {
                        $this->notTheirs($plugin, $person, $owner, null);
                    } elseif ($this->ask($plugin, $transport, $person, $email, $signsIn, null) === null) {
                        $stopped = true;

                        break;
                    } else {
                        $askedHere++;
                    }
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
     * The transports in the order this run asks them: beginning at the one after the transport the last
     * run began at, so each leads a run in its turn; the one it begins at is kept for the next.
     *
     * @param  list<array{0: InstalledPlugin, 1: MessageTransportInterface}>  $finders  The transports, in the registry's order.
     * @return list<array{0: InstalledPlugin, 1: MessageTransportInterface}>
     */
    private function inTurn(array $finders): array
    {
        if ($finders === []) {
            return [];
        }
        $ledBy = $this->cache->get(self::LED_BY);
        $first = 0;
        foreach ($finders as $index => [$plugin]) {
            if ($plugin->recordId === $ledBy) {
                $first = ($index + 1) % count($finders);
            }
        }
        $ordered = [...array_slice($finders, $first), ...array_slice($finders, 0, $first)];
        $this->cache->put(self::LED_BY, $ordered[0][0]->recordId, self::BEFORE_KEPT_SECONDS);

        return $ordered;
    }

    /**
     * The transports in use that carry chat and declare that they find an account by an email address,
     * each guarded.
     *
     * @return list<array{0: InstalledPlugin, 1: MessageTransportInterface}>
     */
    private function finders(): array
    {
        $finders = [];
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $plugin) {
            if ($plugin->recordId === null || ! $plugin->can(MessageTransportAbility::FindsAccountByEmail) || ! MessageTransports::carries($plugin, Channel::ChatDirectMessage)) {
                continue;
            }
            $transport = $this->registry->messageTransport($plugin);
            if ($transport instanceof MessageTransportInterface) {
                $finders[] = [$plugin, $transport];
            }
        }

        return $finders;
    }

    /**
     * The people who stand, have an email address and have no account at a transport, the newest first,
     * from before the last person asked about. Whether one has a match address is asked of each.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  ?int  $before  The row key of the last person read in this turn; null to start one.
     * @param  int  $limit  How many at most.
     * @return list<Person>
     */
    private function candidates(int $pluginRecordId, ?int $before, int $limit): array
    {
        $withEmail = ContactPoint::query()->select('person_id')->where('type', ContactPointType::Email->value);
        $tied = ChatAccount::query()->select('person_id')->where('plugin_id', $pluginRecordId);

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
        $points = ContactPoint::query()->where('type', ContactPointType::Email->value)->whereRaw('lower(value) = lower(?)', [$email])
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
     * Note that an account found by the person's match address could not be tied to them, so no call is
     * made, and untie the match tied there before, which that address no longer bears out.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  Person  $person  The person.
     * @param  ?int  $owner  The row key of the one person an account found by the address is tied to; null for nobody.
     * @param  ?ChatAccount  $held  The match tied there before.
     */
    private function notTheirs(InstalledPlugin $plugin, Person $person, ?int $owner, ?ChatAccount $held): void
    {
        $context = ['plugin' => $plugin->name(), 'personId' => $person->public_id];
        $this->log->info($owner === null
            ? 'The chat transport is not asked: more than one person is known by the address and none signs in with it'
            : 'The chat transport is not asked: another person signs in with the address', $context);
        if ($held !== null && $this->accounts->untieMatch($person, (int) $plugin->recordId)) {
            $this->log->info('The match an earlier address found is untied: the address now asked about is not the person\'s alone', $context);
        }
    }

    /**
     * Ask one transport for the account at an address that is the person's alone, and tie what it finds
     * as a match; the match tied there before is untied where what is found is not tied to them.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  MessageTransportInterface  $transport  The transport, guarded.
     * @param  Person  $person  The person.
     * @param  string  $email  Their match address.
     * @param  bool  $signsIn  Whether they sign in with it.
     * @param  ?ChatAccount  $held  The match tied there before, which what is found replaces.
     * @return ?bool True when an account was tied; false when none was found, it was tied already, it was
     *               untied from them by hand or another person holds it; null when the transport cannot be
     *               asked now.
     */
    private function ask(InstalledPlugin $plugin, MessageTransportInterface $transport, Person $person, string $email, bool $signsIn, ?ChatAccount $held): ?bool
    {
        $context = ['plugin' => $plugin->name(), 'personId' => $person->public_id];
        $found = $transport->findAccountByEmail($email);
        if ($found instanceof Refusal) {
            $this->log->warning('A chat transport could not be asked for an account now', [...$context, 'code' => $found->code->value]);

            return null;
        }
        if ($found !== null && $held?->account === $found) {
            return false;
        }
        $tied = $found !== null && $this->tieFound($plugin, $person, $found, $signsIn, $context);
        if (! $tied && $held !== null && $this->accounts->untieMatch($person, (int) $plugin->recordId)) {
            $this->log->info('The match an earlier address found is untied: the address now asked about finds no account tied to the person', $context);
        }

        return $tied;
    }

    /**
     * Tie an account found as the person's match, and say whether it was.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  Person  $person  The person.
     * @param  string  $found  The account found.
     * @param  bool  $signsIn  Whether they sign in with the address it was found by.
     * @param  array<string, string>  $context  The log's context.
     */
    private function tieFound(InstalledPlugin $plugin, Person $person, string $found, bool $signsIn, array $context): bool
    {
        if ($this->accounts->wasUnlinkedManually($person, (int) $plugin->recordId, $found)) {
            $this->log->info('The chat account found by email was untied from this person by hand, so it is not tied again', $context);

            return false;
        }
        try {
            $tied = $this->accounts->tieMatch($person, $plugin, $found, $signsIn);
        } catch (RecordGone) {
            return false;
        }
        if ($tied instanceof Refusal) {
            if ($tied->code === RefusalCode::ChatAccountTaken) {
                $this->log->info('The chat account found by email is held by another person, so it is not tied', $context);
            }

            return false;
        }
        if ($tied->chatAccount->account !== $found) {
            // A tie by hand or by an import made while the transport was asked is kept.
            return false;
        }
        $this->log->info('A chat account was found by email and tied as a match', $context);

        return true;
    }
}
